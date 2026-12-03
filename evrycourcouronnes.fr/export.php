<?php
// Usage: php export.php [output.ics]
// The site's REST API is disabled and its iCal links exist per event only, but
// https://evrycourcouronnes.fr/evenements/feed/ lists every upcoming event in one
// uncapped RSS feed with start/end dates, place and coordinates; this converts it.
// The feed labels local (Paris) times as "+0000", so the clock values are used as Europe/Paris.

require_once dirname(__DIR__) . '/lib/ics.php';

const FEED = 'https://evrycourcouronnes.fr/evenements/feed/';
const UA = 'Mozilla/5.0 (X11; Linux x86_64; rv:161.0) Gecko/20100101 Firefox/161.0';

function fetchFeed(): SimpleXMLElement
{
    $ch = curl_init(FEED);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_ENCODING => '',
        CURLOPT_USERAGENT => UA,
        CURLOPT_TIMEOUT => 60,
    ]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $xml = $body === false ? false : simplexml_load_string($body);
    if ($code >= 400 || !$xml) {
        throw new RuntimeException("cannot read the feed (HTTP $code)");
    }
    return $xml;
}

// "Thu, 03 Dec 2026 10:00:00 +0000" => "20261203T100000" (clock value kept as is)
function localStamp(string $rfc): ?string
{
    try {
        $d = new DateTimeImmutable($rfc);
    } catch (Exception) {
        return null;
    }
    return $d->format('Y') < 2000 ? null : $d->format('Ymd\THis'); // the feed uses 1970 for "no date"
}

function esc(string $s): string
{
    return str_replace(["\\", ";", ",", "\r\n", "\n", "\r"], ["\\\\", "\\;", "\\,", "\\n", "\\n", "\\n"], $s);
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
    $feed = fetchFeed();
    $ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//event-exporter//evrycourcouronnes//FR\r\nCALSCALE:GREGORIAN\r\n"
        . "X-WR-CALNAME:Agenda Évry-Courcouronnes\r\nX-WR-TIMEZONE:Europe/Paris\r\n"
        . "BEGIN:VTIMEZONE\r\nTZID:Europe/Paris\r\n"
        . "BEGIN:DAYLIGHT\r\nTZOFFSETFROM:+0100\r\nTZOFFSETTO:+0200\r\nTZNAME:CEST\r\nDTSTART:19700329T020000\r\nRRULE:FREQ=YEARLY;BYMONTH=3;BYDAY=-1SU\r\nEND:DAYLIGHT\r\n"
        . "BEGIN:STANDARD\r\nTZOFFSETFROM:+0200\r\nTZOFFSETTO:+0100\r\nTZNAME:CET\r\nDTSTART:19701025T030000\r\nRRULE:FREQ=YEARLY;BYMONTH=10;BYDAY=-1SU\r\nEND:STANDARD\r\n"
        . "END:VTIMEZONE\r\n";
    $count = 0;
    $skipped = 0;

    foreach ($feed->channel->item as $item) {
        $start = localStamp((string)$item->evStartdate);
        if (!$start) {
            $skipped++;
            continue;
        }
        $end = localStamp((string)$item->evEnddate);
        $link = (string)$item->link;
        $desc = trim((string)$item->description);
        $category = trim(preg_replace('/^<!\[CDATA\[|\]\]>$/', '', html_entity_decode((string)$item->category)));

        $lines = [
            'BEGIN:VEVENT',
            'UID:' . $item->guid . '@evrycourcouronnes.fr',
            'DTSTAMP:' . gmdate('Ymd\THis\Z', strtotime((string)$item->pubDate) ?: 0),
            "DTSTART;TZID=Europe/Paris:$start",
        ];
        if ($end && $end > $start) {
            $lines[] = "DTEND;TZID=Europe/Paris:$end";
        }
        $lines[] = 'SUMMARY:' . esc(trim((string)$item->title));
        $loc = trim((string)$item->evLocation);
        if ($loc !== '') {
            // Add the city to venue names, but not to free-text sentences or if already present.
            if (!str_ends_with($loc, '.') && !preg_match('/Évry|Evry|Courcouronnes/iu', $loc)) {
                $loc .= ', 91000 Évry-Courcouronnes';
            }
            $lines[] = 'LOCATION:' . esc($loc);
        }
        if ((string)$item->geoLat !== '' && (string)$item->geoLong !== '') {
            $lines[] = 'GEO:' . (float)$item->geoLat . ';' . (float)$item->geoLong;
        }
        if ($category !== '') {
            $lines[] = 'CATEGORIES:' . esc($category);
        }
        $lines[] = 'DESCRIPTION:' . esc(trim($desc));
        $lines[] = 'URL:' . $link;
        $pub = strtotime((string)$item->pubDate);
        array_push($lines, ...ics_common($pub ? gmdate('Y-m-d H:i:s', $pub) : null));
        $html = $desc === '' ? '' : (str_contains($desc, '<') ? $desc : ics_text_to_html($desc));
        $enclosure = $item->enclosure ? (string)$item->enclosure['url'] : null;
        foreach ([
            ics_alt_desc($html),
            ics_attach($enclosure, $item->enclosure ? ((string)$item->enclosure['type'] ?: null) : null),
        ] as $extra) {
            $extra && $lines[] = $extra;
        }
        $lines[] = 'END:VEVENT';
        foreach ($lines as $l) {
            $ics .= fold($l);
        }
        $count++;
    }

    return [$ics . "END:VCALENDAR\r\n", ['written' => $count, 'skipped' => $skipped]];
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    [$ics, $stats] = build_calendar();
    $out = $argv[1] ?? 'events.ics';
    file_put_contents($out, $ics);
    echo "Wrote {$stats['written']} events to $out ({$stats['skipped']} without date skipped)\n";
}
