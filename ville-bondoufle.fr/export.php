<?php
// Usage: php export.php [output.ics]
// Lists events through the WordPress REST API, reads the dates from the hidden
// "ics" form of each event page (the REST "date" field is only the publish date),
// and writes one iCalendar file. Events are exported as all-day (the site's
// 9:00-10:00 times are placeholders).

require_once dirname(__DIR__) . '/lib/ics.php';

const BASE = 'https://www.ville-bondoufle.fr';
const UA = 'Mozilla/5.0 (X11; Linux x86_64; rv:161.0) Gecko/20100101 Firefox/161.0';

function fetch(string $url): string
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
    if ($body === false || $code >= 400) {
        throw new RuntimeException("HTTP $code for $url");
    }
    return $body;
}

function listEvents(): array
{
    $events = [];
    for ($page = 1;; $page++) {
        try {
            $batch = json_decode(fetch(BASE . "/wp-json/wp/v2/evenement?per_page=100&page=$page&_embed=wp:featuredmedia"), true);
        } catch (RuntimeException $e) {
            break; // past the last page
        }
        if (!$batch) {
            break;
        }
        array_push($events, ...$batch);
        if (count($batch) < 100) {
            break;
        }
    }
    return $events;
}

function formFields(string $html): array
{
    $doc = new DOMDocument();
    @$doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
    $xp = new DOMXPath($doc);
    $fields = [];
    foreach ($xp->query('//form[starts-with(@id,"ics-")]//input[@type="hidden"]') as $in) {
        $fields[$in->getAttribute('name')] = $in->getAttribute('value');
    }
    return $fields;
}

function parseDate(string $s): ?DateTimeImmutable
{
    // e.g. "2026-12-4 9:00AM"
    $d = DateTimeImmutable::createFromFormat('Y-n-j g:iA', trim($s), new DateTimeZone('Europe/Paris'));
    return $d ?: null;
}

function esc(string $s): string
{
    $s = str_replace(["\\", ";", ",", "\r\n", "\n", "\r"], ["\\\\", "\\;", "\\,", "\\n", "\\n", "\\n"], $s);
    return $s;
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

function logmsg(string $m): void
{
    PHP_SAPI === 'cli' ? fwrite(STDERR, $m . "\n") : error_log($m);
}

function build_calendar(): array
{
    $ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//event-exporter//bondoufle//FR\r\nCALSCALE:GREGORIAN\r\nX-WR-CALNAME:Agenda Bondoufle\r\n";
    $count = 0;

    foreach (listEvents() as $ev) {
        $url = $ev['link'];
        try {
            $f = formFields(fetch($url));
        } catch (RuntimeException $e) {
            logmsg("skip $url: {$e->getMessage()}");
            continue;
        }
        $start = parseDate($f['ics_date_start'] ?? '');
        $end = parseDate($f['ics_date_end'] ?? '') ?? $start;
        if (!$start) {
            logmsg("skip $url: no date");
            continue;
        }
        if ($end < $start) {
            $end = $start;
        }
        $title = html_entity_decode(strip_tags($ev['title']['rendered']), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = html_entity_decode(strip_tags(preg_replace('#</(p|li|h\d|div)>|<br\s*/?>#i', "\n", $ev['content']['rendered'])), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim(preg_replace("/\n\s*\n+/", "\n", $text));

        $location = trim($f['ics_location'] ?? '');
        $media = $ev['_embedded']['wp:featuredmedia'][0] ?? [];
        $lines = [
            'BEGIN:VEVENT',
            'UID:' . $ev['id'] . '@ville-bondoufle.fr',
            'DTSTAMP:' . gmdate('Ymd\THis\Z', strtotime($ev['modified_gmt'] . ' UTC')),
            'DTSTART;VALUE=DATE:' . $start->format('Ymd'),
            'DTEND;VALUE=DATE:' . $end->modify('+1 day')->format('Ymd'),
            'SUMMARY:' . esc($title),
            'LOCATION:' . esc($location),
            'DESCRIPTION:' . esc($text),
            'URL:' . $url,
            ...ics_common($ev['modified_gmt']),
        ];
        foreach ([
            ics_geo_line($location, dirname(__DIR__) . '/cache/geocode.json'),
            ics_alt_desc($ev['content']['rendered']),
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

    $ics .= "END:VCALENDAR\r\n";
    return [$ics, ['written' => $count]];
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    [$ics, $stats] = build_calendar();
    $out = $argv[1] ?? 'events.ics';
    file_put_contents($out, $ics);
    echo "Wrote {$stats['written']} events to $out\n";
}
