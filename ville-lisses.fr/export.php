<?php
// Usage: php export.php [output.ics] [--all]
// Lists events through the WordPress REST API, then reads each event page: the REST
// "date" field is only the publish date, the real dates are in the page's
// "article-date" block (e.g. "Le 13 décembre 2026 à 17h", "Du 11 au 12 décembre 2026").
// Single-day events get their start/end time when the text gives one; multi-day
// events are all-day. The date text is repeated in the description.
// Page data is cached by the event's REST "modified" date. Events that already
// ended are skipped; --all keeps them.

require_once dirname(__DIR__) . '/lib/ics.php';

const BASE = 'https://www.ville-lisses.fr';
const UA = 'Mozilla/5.0 (X11; Linux x86_64; rv:161.0) Gecko/20100101 Firefox/161.0';
const MONTHS = [
    'janvier' => 1, 'février' => 2, 'fevrier' => 2, 'mars' => 3, 'avril' => 4, 'mai' => 5, 'juin' => 6,
    'juillet' => 7, 'août' => 8, 'aout' => 8, 'septembre' => 9, 'octobre' => 10, 'novembre' => 11,
    'décembre' => 12, 'decembre' => 12,
];

function logmsg(string $m): void
{
    PHP_SAPI === 'cli' ? fwrite(STDERR, $m . "\n") : error_log($m);
}

function fetch(string $url): ?string
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_ENCODING => '',
        CURLOPT_USERAGENT => UA,
        CURLOPT_TIMEOUT => 30,
    ]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ($body !== false && $code < 400) ? $body : null;
}

function restAll(string $route, string $fields, string $embed = ''): array
{
    $all = [];
    for ($page = 1;; $page++) {
        $body = fetch(BASE . "/wp-json/wp/v2/$route?per_page=100&page=$page&_fields=$fields" . ($embed ? "&_embed=$embed" : ''));
        $batch = $body ? json_decode($body, true) : null;
        if (!$batch) {
            break; // past the last page
        }
        array_push($all, ...$batch);
        if (count($batch) < 100) {
            break;
        }
    }
    return $all;
}

function termNames(string $taxonomy): array
{
    $names = [];
    foreach (restAll($taxonomy, 'id,name') as $t) {
        $names[$t['id']] = html_entity_decode($t['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    return $names;
}

/** Reads the dates of an event page: ['from' => 'Y-m-d', 'to' => 'Y-m-d', 'text' => '...'] or null. */
function parsePageDates(string $html): ?array
{
    if (!preg_match('#class="article-date">(.*?)</div>#s', $html, $m)) {
        return null;
    }
    $block = $m[1];
    $part = function (string $cls) use ($block): ?array {
        // The wrapper span ends with two closing tags: the last field's and its own.
        if (!preg_match('#class="date date-' . $cls . '">(.*?)</span>\s*</span>#s', $block, $mm)) {
            return null;
        }
        $inner = $mm[1];
        $d = preg_match('#date-day">(\d+)#', $inner, $x) ? (int)$x[1] : null;
        $mo = preg_match('#date-month">([^<]+)#', $inner, $x) ? (MONTHS[mb_strtolower(trim($x[1]))] ?? null) : null;
        $y = preg_match('#date-year">(\d+)#', $inner, $x) ? (int)$x[1] : null;
        return [$d, $mo, $y];
    };
    $from = $part('from');
    $to = $part('to') ?? $from;
    if (!$from || !$from[0]) {
        return null;
    }
    // "Du 11 au 12 décembre 2026": the first date borrows the month and year of the last one.
    $from[1] ??= $to[1];
    $from[2] ??= $to[2];
    $to[1] ??= $from[1];
    $to[2] ??= $from[2];
    if (!$from[1] || !$from[2] || !$to[0] || !$to[1] || !$to[2]) {
        return null;
    }
    $text = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($block), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    return [
        'from' => sprintf('%04d-%02d-%02d', $from[2], $from[1], $from[0]),
        'to' => sprintf('%04d-%02d-%02d', $to[2], $to[1], $to[0]),
        'text' => $text,
    ];
}

/** Start/end clock times ("de 7h à 12h", "18h - 00h", "à 17h30", "dès 10h") as ['HHMMSS', 'HHMMSS'|null], or null. */
function parseTimes(string $text): ?array
{
    $t = preg_replace('/\d{1,2} (?:' . implode('|', array_keys(MONTHS)) . ') \d{4}/iu', '', $text);
    $one = '(\d{1,2})h(\d{2})?';
    if (!preg_match("/$one/", $t, $a)) {
        return null;
    }
    $fmt = fn($m) => sprintf('%02d%02d00', $m[1], $m[2] ?? 0);
    $end = null;
    if (preg_match("/$one\s*(?:à|-|–)\s*$one/u", $t, $r)) {
        $end = sprintf('%02d%02d00', $r[3], $r[4] ?? 0);
    }
    return [$fmt($a), $end];
}

function esc(string $s): string
{
    return str_replace(["\\", ";", ",", "\r\n", "\n", "\r"], ["\\\\", "\\;", "\\,", "\\n", "\\n", "\\n"], $s);
}

function plain(?string $html): string
{
    $text = preg_replace('#</(p|li|h\d|div|tr)>|<br\s*/?>#i', "\n", (string)$html);
    $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = str_replace("\u{a0}", ' ', $text);
    return trim(preg_replace("/[ \t]*\n\s*\n+/", "\n", $text));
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

/**
 * @return array{0: string, 1: array} the calendar and run statistics
 */
function build_calendar(?string $cacheFile = null, bool $keepPast = false): array
{
    $events = restAll('evenement', 'id,link,modified,modified_gmt,title,content,place,event_theme,_links,_embedded', 'wp:featuredmedia');
    $places = termNames('place');
    $themes = termNames('event_theme');
    $cache = $cacheFile && is_file($cacheFile) ? (json_decode(file_get_contents($cacheFile), true) ?: []) : [];

    $newCache = [];
    $fetched = $failed = 0;
    foreach ($events as $ev) {
        $id = $ev['id'];
        if (($cache[$id]['modified'] ?? null) === $ev['modified']) {
            $newCache[$id] = $cache[$id];
            continue;
        }
        $fetched++;
        $html = fetch($ev['link']);
        $dates = $html ? parsePageDates($html) : null;
        if (!$dates) {
            $failed++;
            logmsg("no date found for {$ev['link']}");
            continue; // not cached, retried on the next run
        }
        $newCache[$id] = ['modified' => $ev['modified'], 'dates' => $dates];
    }
    if ($cacheFile) {
        file_put_contents($cacheFile, json_encode($newCache, JSON_UNESCAPED_UNICODE), LOCK_EX);
    }

    $today = (new DateTimeImmutable('now', new DateTimeZone('Europe/Paris')))->format('Y-m-d');
    $ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//event-exporter//lisses//FR\r\nCALSCALE:GREGORIAN\r\n"
        . "X-WR-CALNAME:Agenda Lisses\r\nX-WR-TIMEZONE:Europe/Paris\r\n"
        . "BEGIN:VTIMEZONE\r\nTZID:Europe/Paris\r\n"
        . "BEGIN:DAYLIGHT\r\nTZOFFSETFROM:+0100\r\nTZOFFSETTO:+0200\r\nTZNAME:CEST\r\nDTSTART:19700329T020000\r\nRRULE:FREQ=YEARLY;BYMONTH=3;BYDAY=-1SU\r\nEND:DAYLIGHT\r\n"
        . "BEGIN:STANDARD\r\nTZOFFSETFROM:+0200\r\nTZOFFSETTO:+0100\r\nTZNAME:CET\r\nDTSTART:19701025T030000\r\nRRULE:FREQ=YEARLY;BYMONTH=10;BYDAY=-1SU\r\nEND:STANDARD\r\n"
        . "END:VTIMEZONE\r\n";
    $count = 0;

    foreach ($events as $ev) {
        $d = $newCache[$ev['id']]['dates'] ?? null;
        if (!$d || (!$keepPast && $d['to'] < $today)) {
            continue;
        }
        $from = str_replace('-', '', $d['from']);
        $to = str_replace('-', '', $d['to']);
        $times = $from === $to ? parseTimes($d['text']) : null;

        $lines = ['BEGIN:VEVENT', 'UID:' . $ev['id'] . '@ville-lisses.fr', 'DTSTAMP:' . gmdate('Ymd\THis\Z', strtotime($ev['modified_gmt'] . ' UTC'))];
        if ($times) {
            $lines[] = "DTSTART;TZID=Europe/Paris:{$from}T{$times[0]}";
            if ($times[1] && $times[1] > $times[0]) {
                $lines[] = "DTEND;TZID=Europe/Paris:{$from}T{$times[1]}";
            }
        } else {
            $lines[] = "DTSTART;VALUE=DATE:$from";
            $lines[] = 'DTEND;VALUE=DATE:' . (new DateTimeImmutable($d['to']))->modify('+1 day')->format('Ymd');
        }
        $lines[] = 'SUMMARY:' . esc(plain($ev['title']['rendered']));
        $where = array_filter(array_map(fn($i) => $places[$i] ?? null, $ev['place'] ?? []));
        if ($where) {
            $loc = implode(', ', $where);
            if (stripos($loc, 'Lisses') === false) {
                $loc .= ', 91090 Lisses';
            }
            $lines[] = 'LOCATION:' . esc($loc);
            if ($geo = ics_geo_line($loc, dirname(__DIR__) . '/cache/geocode.json')) {
                $lines[] = $geo;
            }
        }
        $cats = array_filter(array_map(fn($i) => $themes[$i] ?? null, $ev['event_theme'] ?? []));
        if ($cats) {
            $lines[] = 'CATEGORIES:' . implode(',', array_map('esc', $cats));
        }
        $lines[] = 'DESCRIPTION:' . esc(implode("\n", array_filter([$d['text'], plain($ev['content']['rendered'])])));
        $lines[] = 'URL:' . $ev['link'];
        array_push($lines, ...ics_common($ev['modified_gmt']));
        $media = $ev['_embedded']['wp:featuredmedia'][0] ?? [];
        foreach ([
            ics_alt_desc('<p>' . htmlspecialchars($d['text']) . '</p>' . $ev['content']['rendered']),
            ics_attach($media['source_url'] ?? null, $media['mime_type'] ?? null),
        ] as $extra) {
            $extra && $lines[] = $extra;
        }
        $lines[] = 'END:VEVENT';
        foreach ($lines as $l) {
            $ics .= fold($l);
        }
        $count++;
    }

    return [$ics . "END:VCALENDAR\r\n", ['listed' => count($events), 'fetched' => $fetched, 'failed' => $failed, 'written' => $count]];
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    $out = 'events.ics';
    $keepPast = false;
    foreach (array_slice($argv, 1) as $a) {
        $a === '--all' ? $keepPast = true : $out = $a;
    }
    [$ics, $stats] = build_calendar(__DIR__ . '/cache.json', $keepPast);
    file_put_contents($out, $ics);
    echo "{$stats['written']} events written to $out ({$stats['listed']} listed, {$stats['fetched']} fetched, {$stats['failed']} without date)\n";
}
