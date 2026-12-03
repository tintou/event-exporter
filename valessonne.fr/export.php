<?php
// Usage: php export.php [output.ics]
// The agenda page is a JavaScript app fed by a public JSON API
// (https://api.valessonne.fr/public/v1/collections/events/); this reads that API
// directly (20 events per page) and writes one iCalendar file.

const API = 'https://api.valessonne.fr/public/v1/collections/events/';
const UA = 'Mozilla/5.0 (X11; Linux x86_64; rv:161.0) Gecko/20100101 Firefox/161.0';

function logmsg(string $m): void
{
    PHP_SAPI === 'cli' ? fwrite(STDERR, $m . "\n") : error_log($m);
}

function fetchJson(string $url): array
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
    $data = $body === false ? null : json_decode($body, true);
    if ($code >= 400 || !is_array($data)) {
        throw new RuntimeException("HTTP $code for $url");
    }
    return $data;
}

function listEvents(): array
{
    $events = [];
    $total = null;
    for ($page = 1; $total === null || count($events) < $total; $page++) {
        $res = fetchJson(API . "?page=$page&sort_by=start_at&order_by=asc");
        $total = $res['meta']['total_count'] ?? 0;
        if (!$res['data'] || $page > 500) {
            break;
        }
        foreach ($res['data'] as $item) {
            $events[$item['collectionnable']['id']] = $item; // keyed by id: guards against repeated pages
        }
    }
    return $events;
}

function utc(string $iso): string
{
    return (new DateTimeImmutable($iso))->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z');
}

function esc(string $s): string
{
    return str_replace(["\\", ";", ",", "\r\n", "\n", "\r"], ["\\\\", "\\;", "\\,", "\\n", "\\n", "\\n"], $s);
}

function plain(?string $html): string
{
    $text = preg_replace('#</(p|li|h\d|div|figure)>|<br\s*/?>#i', "\n", (string)$html);
    $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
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
function build_calendar(): array
{
    $ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//event-exporter//valessonne//FR\r\nCALSCALE:GREGORIAN\r\nX-WR-CALNAME:Agenda Val d'Essonne\r\n";
    $count = 0;

    foreach (listEvents() as $item) {
        $e = $item['collectionnable'];
        if (!empty($e['deleted_at']) || empty($e['start_at'])) {
            continue;
        }
        $slug = $item['collection']['slug'];
        $location = trim(implode(' ', array_filter([$e['address'] ?? '', $e['zipcode'] ?? '', $e['city'] ?? ''])));
        $desc = array_filter([
            plain($e['content'] ?? ''),
            plain($e['informations'] ?? ''),
            !empty($e['register_url']) ? 'Inscription : ' . $e['register_url'] : '',
        ]);
        $lines = [
            'BEGIN:VEVENT',
            'UID:' . $e['id'] . '@valessonne.fr',
            'DTSTAMP:' . utc($e['updated_at'] ?? $e['start_at']),
            'DTSTART:' . utc($e['start_at']),
        ];
        if (!empty($e['finish_at'])) {
            $lines[] = 'DTEND:' . utc($e['finish_at']);
        }
        $lines[] = 'SUMMARY:' . esc(plain($e['title']));
        if ($location !== '') {
            $lines[] = 'LOCATION:' . esc($location);
        }
        $lines[] = 'DESCRIPTION:' . esc(implode("\n", $desc));
        $lines[] = 'URL:https://valessonne.fr/agenda/' . $slug;
        $lines[] = 'END:VEVENT';
        foreach ($lines as $l) {
            $ics .= fold($l);
        }
        $count++;
    }

    return [$ics . "END:VCALENDAR\r\n", ['written' => $count]];
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    [$ics, $stats] = build_calendar();
    $out = $argv[1] ?? 'events.ics';
    file_put_contents($out, $ics);
    echo "Wrote {$stats['written']} events to $out\n";
}
