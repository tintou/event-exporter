<?php
// Usage: php export.php [output.ics] [--all]
// Lists events through the WordPress REST API, downloads each event's own
// iCal file (<event url>/ical/) and merges them into one calendar.
// The global /evenements/ical/ feed is capped at 50 events, hence the per-event fetch.
// By default events that already ended are skipped; --all keeps them.
// Downloaded iCal blocks are cached by the event's REST "modified" date, so
// repeated runs only fetch new or changed events.

require_once dirname(__DIR__) . '/lib/ics.php';

const BASE = 'https://www.grandparissud.fr';
const CONCURRENCY = 6;
const UA = 'Mozilla/5.0 (X11; Linux x86_64; rv:161.0) Gecko/20100101 Firefox/161.0';

function progress(string $m): void
{
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, "\r$m\e[K");
    }
}

function logmsg(string $m): void
{
    PHP_SAPI === 'cli' ? fwrite(STDERR, "\n$m\n") : error_log($m);
}

function newHandle(string $url)
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_ENCODING => '',
        CURLOPT_TIMEOUT => 30,
        // The site answers 403 to non-browser user agents.
        CURLOPT_HTTPHEADER => ['User-Agent: ' . UA, 'Accept-Language: fr-FR,fr;q=0.9'],
    ]);
    return $ch;
}

function fetch(string $url): ?string
{
    $ch = newHandle($url);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ($body !== false && $code < 400) ? $body : null;
}

function listEventLinks(): array
{
    $links = [];
    for ($page = 1;; $page++) {
        $body = fetch(BASE . "/wp-json/wp/v2/event?per_page=100&page=$page&_fields=id,link,modified");
        $batch = $body ? json_decode($body, true) : null;
        if (!$batch) {
            break; // past the last page
        }
        foreach ($batch as $ev) {
            $links[$ev['id']] = ['link' => $ev['link'], 'modified' => $ev['modified']];
        }
        progress('listing events: ' . count($links));
    }
    return $links;
}

function fetchAll(array $urls): array
{
    $results = [];
    $queue = $urls;
    $mh = curl_multi_init();
    $active = [];
    $done = 0;
    $total = count($urls);
    do {
        while (count($active) < CONCURRENCY && $queue) {
            $id = array_key_first($queue);
            $ch = newHandle($queue[$id]);
            unset($queue[$id]);
            curl_multi_add_handle($mh, $ch);
            $active[spl_object_id($ch)] = [$id, $ch];
        }
        curl_multi_exec($mh, $running);
        curl_multi_select($mh, 1.0);
        while ($info = curl_multi_info_read($mh)) {
            $key = spl_object_id($info['handle']);
            [$id, $ch] = $active[$key];
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $results[$id] = ($info['result'] === CURLE_OK && $code < 400) ? curl_multi_getcontent($ch) : null;
            curl_multi_remove_handle($mh, $ch);
            unset($active[$key]);
            progress('downloading: ' . ++$done . "/$total");
        }
    } while ($active || $queue);
    curl_multi_close($mh);
    return $results;
}

function fold(string $line): string
{
    $out = '';
    while (strlen($line) > 75) {
        $cut = 75;
        while ($cut > 0 && (ord($line[$cut]) & 0xC0) === 0x80) {
            $cut--; // don't split a UTF-8 sequence
        }
        $out .= substr($line, 0, $cut) . "\r\n ";
        $line = substr($line, $cut);
    }
    return $out . $line . "\r\n";
}

function icsTime(string $line): ?int
{
    if (!preg_match('/:(\d{8})(?:T(\d{6})Z?)?$/', $line, $m)) {
        return null;
    }
    return strtotime($m[1] . ($m[2] ?? '000000') . ' UTC');
}

function parseBlocks(string $ics): array
{
    $unfolded = preg_replace("/\r?\n[ \t]/", '', $ics);
    if (!preg_match_all('/^BEGIN:VEVENT\r?\n.*?^END:VEVENT/ms', $unfolded, $m)) {
        return [];
    }
    $events = [];
    foreach ($m[0] as $block) {
        $lines = array_values(array_filter(
            preg_split('/\r?\n/', str_replace(['&nbsp\;', '&nbsp;'], ' ', $block)),
            fn($l) => $l !== ''
        ));
        $end = null;
        foreach ($lines as $l) {
            if (str_starts_with($l, 'DTEND') || (!$end && str_starts_with($l, 'DTSTART'))) {
                $end = icsTime($l) ?? $end;
            }
        }
        $events[] = ['end' => $end, 'lines' => $lines];
    }
    return $events;
}

// Completes a downloaded event: the venue comes from the event page (<place>, see pagePlace()),
// falling back to the description ("Où ? <place>"), and the importer also reads LOCATION, GEO,
// X-ALT-DESC, STATUS and CLASS.
function enrichLines(array $lines, ?array $place = null): array
{
    // The source writes Paris local times with a "Z" suffix: declare them as Europe/Paris instead.
    $lines = array_map(
        fn($l) => preg_replace('/^(DTSTART|DTEND):(\d{8}T\d{6})Z$/', '$1;TZID=Europe/Paris:$2', $l),
        $lines
    );
    $has = fn(string $p) => array_filter($lines, fn($l) => preg_match('/^' . $p . '[:;]/', $l));
    $desc = null;
    foreach ($lines as $l) {
        if (str_starts_with($l, 'DESCRIPTION:')) {
            $desc = strtr(substr($l, 12), ['\\n' => "\n", '\\N' => "\n", '\\,' => ',', '\\;' => ';', '\\\\' => '\\']);
        }
    }
    $extra = [];
    if (!$has('LOCATION') && $place) {
        $extra[] = 'LOCATION:' . ics_esc($place['location']);
        if (!$has('GEO')) {
            $extra[] = "GEO:{$place['lat']};{$place['lon']}";
        }
    } elseif (!$has('LOCATION') && $desc !== null && preg_match('/^Où ?\?\s*(.+)$/mu', $desc, $m)) {
        $loc = trim(preg_replace('/\s+/u', ' ', $m[1]));
        $extra[] = 'LOCATION:' . ics_esc($loc);
        if (!$has('GEO') && ($geo = ics_geo_line($loc, dirname(__DIR__) . '/cache/geocode.json'))) {
            $extra[] = $geo;
        }
    }
    if (!$has('(?:X-)?ALT-DESC') && $desc !== null && ($alt = ics_alt_desc(ics_text_to_html($desc)))) {
        $extra[] = $alt;
    }
    foreach (['STATUS', 'CLASS'] as $p) {
        if (!$has($p)) {
            $extra[] = $p . ':' . ($p === 'STATUS' ? 'CONFIRMED' : 'PUBLIC');
        }
    }
    // insert before END:VEVENT
    array_splice($lines, count($lines) - 1, 0, $extra);
    return $lines;
}

// Venue shown on the event page (map marker + address), or null when the page has none.
function pagePlace(string $html): ?array
{
    if (!preg_match('/js-map-marker"[^>]*data-title="([^"]*)"[^>]*data-lat="([^"]*)" data-lon="([^"]*)"/u', $html, $m)) {
        return null;
    }
    $name = trim(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    $address = '';
    if (preg_match('/class="ghost" >Adresse:<\/span>(.*?)<\/a>/su', $html, $a)) {
        $address = preg_replace('/,?\s*<br\s*\/?>\s*/u', ', ', $a[1]);
        $address = html_entity_decode(strip_tags($address), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $address = trim(preg_replace('/\s+/u', ' ', $address), ' ,');
    }
    return [
        'location' => $address !== '' ? "$name, $address" : $name,
        'lat' => $m[2],
        'lon' => $m[3],
    ];
}

/**
 * @return array{0: string, 1: array} the calendar and run statistics
 */
function build_calendar(?string $cacheFile = null, bool $keepPast = false): array
{
    $links = listEventLinks();
    $cache = $cacheFile && is_file($cacheFile) ? (json_decode(file_get_contents($cacheFile), true) ?: []) : [];

    $todo = [];
    foreach ($links as $id => $info) {
        if (($cache[$id]['modified'] ?? null) !== $info['modified']) {
            $todo[$id] = rtrim($info['link'], '/') . '/ical/';
        }
    }
    $feeds = fetchAll($todo);

    $now = time();
    $failed = 0;
    $newCache = [];
    foreach ($links as $id => $info) {
        if (!isset($todo[$id])) {
            $newCache[$id] = $cache[$id];
            continue;
        }
        $ics = $feeds[$id] ?? null;
        if (!$ics) {
            $failed++;
            logmsg("download failed for {$info['link']}");
            continue; // not cached, retried on the next run
        }
        // Some events have an empty calendar (no date); cache that too.
        $newCache[$id] = ['modified' => $info['modified'], 'events' => parseBlocks($ics)];
    }

    // The iCal feed gives no venue, so the page of each current event is fetched once
    // (a missing 'place' key means "not fetched yet"; null means the page has no venue).
    $pages = [];
    foreach ($newCache as $id => $entry) {
        $current = array_filter($entry['events'], fn($ev) => $keepPast || $ev['end'] === null || $ev['end'] >= $now);
        if (!array_key_exists('place', $entry) && $current) {
            $pages[$id] = $links[$id]['link'];
        }
    }
    foreach (fetchAll($pages) as $id => $html) {
        if ($html === null) {
            logmsg("page download failed for {$links[$id]['link']}");
            continue; // retried on the next run
        }
        $newCache[$id]['place'] = pagePlace($html);
    }
    if ($cacheFile) {
        file_put_contents($cacheFile, json_encode($newCache, JSON_UNESCAPED_UNICODE), LOCK_EX);
    }

    $count = 0;
    $cal = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//event-exporter//grandparissud//FR\r\nCALSCALE:GREGORIAN\r\nX-WR-CALNAME:Agenda Grand Paris Sud\r\nX-WR-TIMEZONE:Europe/Paris\r\nBEGIN:VTIMEZONE\r\nTZID:Europe/Paris\r\nBEGIN:DAYLIGHT\r\nTZOFFSETFROM:+0100\r\nTZOFFSETTO:+0200\r\nTZNAME:CEST\r\nDTSTART:19700329T020000\r\nRRULE:FREQ=YEARLY;BYMONTH=3;BYDAY=-1SU\r\nEND:DAYLIGHT\r\nBEGIN:STANDARD\r\nTZOFFSETFROM:+0200\r\nTZOFFSETTO:+0100\r\nTZNAME:CET\r\nDTSTART:19701025T030000\r\nRRULE:FREQ=YEARLY;BYMONTH=10;BYDAY=-1SU\r\nEND:STANDARD\r\nEND:VTIMEZONE\r\n";
    foreach ($newCache as $entry) {
        foreach ($entry['events'] as $ev) {
            if (!$keepPast && $ev['end'] !== null && $ev['end'] < $now) {
                continue;
            }
            foreach (enrichLines($ev['lines'], $entry['place'] ?? null) as $l) {
                $cal .= fold($l);
            }
            $count++;
        }
    }
    $cal .= "END:VCALENDAR\r\n";

    return [$cal, ['listed' => count($links), 'fetched' => count($todo), 'failed' => $failed, 'written' => $count]];
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    $out = 'events.ics';
    $keepPast = false;
    foreach (array_slice($argv, 1) as $a) {
        $a === '--all' ? $keepPast = true : $out = $a;
    }
    [$ics, $stats] = build_calendar(__DIR__ . '/cache.json', $keepPast);
    file_put_contents($out, $ics);
    echo "\n{$stats['written']} events written to $out ({$stats['listed']} listed, {$stats['fetched']} fetched, {$stats['failed']} download failures)\n";
}
