<?php
// Helpers shared by the exporters, to give the feeds the properties read by
// https://github.com/dindy/event-parser (X-ALT-DESC, ATTACH, GEO, STATUS, CLASS, LAST-MODIFIED).

function ics_esc(string $s): string
{
    return str_replace(["\\", ";", ",", "\r\n", "\n", "\r"], ["\\\\", "\\;", "\\,", "\\n", "\\n", "\\n"], $s);
}

// Keeps only simple formatting tags; the importer stores the result as the event description.
function ics_clean_html(string $html): string
{
    $html = preg_replace('#<(script|style|svg|iframe|form)\b.*?</\1>#is', '', $html);
    $html = strip_tags($html, '<p><br><a><ul><ol><li><strong><b><em><i><h2><h3><h4>');
    // drop every attribute except the href of links
    $html = preg_replace_callback('#<(\w+)([^>]*)>#', function ($m) {
        $href = $m[1] === 'a' && preg_match('#\shref="(https?://[^"]*)"#i', $m[2], $h) ? ' href="' . $h[1] . '"' : '';
        return "<{$m[1]}$href>";
    }, $html);
    $html = str_replace("\u{a0}", ' ', $html);
    $html = preg_replace('#<p>\s*</p>#', '', $html);
    return trim(preg_replace('/\s+/', ' ', $html));
}

function ics_text_to_html(string $text): string
{
    $html = htmlspecialchars($text, ENT_COMPAT | ENT_HTML5, 'UTF-8');
    $html = preg_replace('#(https?://[^\s<]+)#', '<a href="$1">$1</a>', $html);
    return '<p>' . str_replace("\n", '<br>', trim($html)) . '</p>';
}

function ics_alt_desc(string $html): ?string
{
    $html = ics_clean_html($html);
    return $html === '' ? null : 'X-ALT-DESC;FMTTYPE=text/html:' . ics_esc($html);
}

function ics_attach(?string $url, ?string $mime = null): ?string
{
    if (!$url || !preg_match('#^https?://#', $url)) {
        return null;
    }
    $mime ??= match (strtolower(pathinfo(parse_url($url, PHP_URL_PATH) ?? '', PATHINFO_EXTENSION))) {
        'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp', default => 'image/jpeg',
    };
    return "ATTACH;FMTTYPE=$mime:$url";
}

// Properties every event gets; $modifiedGmt is a "Y-m-d H:i:s" UTC date.
function ics_common(?string $modifiedGmt = null): array
{
    $lines = ['STATUS:CONFIRMED', 'CLASS:PUBLIC'];
    if ($modifiedGmt && ($t = strtotime($modifiedGmt . ' UTC'))) {
        $lines[] = 'LAST-MODIFIED:' . gmdate('Ymd\THis\Z', $t);
    }
    return $lines;
}

// "Salle X, 12 rue Y, 91000 Ville" => ['lat' => .., 'lon' => ..] through OpenStreetMap Nominatim.
// Only street addresses (number + street) are looked up, and only matches resolved to a house number
// are kept, so a venue name never ends up with wrong coordinates. Results (also misses) are cached
// in $cacheFile, and requests respect Nominatim's usage policy (identifying User-Agent, max 1 req/s).
function ics_geocode(string $location, string $cacheFile): ?array
{
    if (!preg_match('/\b\d+(?:\s*(?:bis|ter))?,?\s+(?:rue|avenue|av\.|boulevard|bd|chemin|place|allée|allee|impasse|route|cours|square|quai|passage|promenade|esplanade)\b/iu', $location)) {
        return null;
    }
    $location = preg_replace('/,\s*France$/iu', '', trim($location));
    static $cache = null;
    static $lastRequest = 0.0;
    if ($cache === null) {
        $cache = is_file($cacheFile) ? (json_decode(file_get_contents($cacheFile), true) ?: []) : [];
    }
    if (array_key_exists($location, $cache)) {
        return $cache[$location];
    }
    $wait = 1.1 - (microtime(true) - $lastRequest);
    if ($wait > 0) {
        usleep((int) ($wait * 1_000_000));
    }
    $lastRequest = microtime(true);
    $ch = curl_init('https://nominatim.openstreetmap.org/search?format=jsonv2&limit=1&addressdetails=1&countrycodes=fr&q=' . rawurlencode($location));
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_HTTPHEADER => ['User-Agent: event-exporter/1.0 (tintou@noel.tf)', 'Accept-Language: fr'],
    ]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $results = $body === false || $code >= 400 ? null : json_decode($body, true);
    if (!is_array($results)) {
        return null; // transient failure: not cached
    }
    $r = $results[0] ?? null;
    $geo = null;
    if ($r && isset($r['address']['house_number'], $r['lat'], $r['lon'])) {
        $geo = ['lat' => round((float) $r['lat'], 6), 'lon' => round((float) $r['lon'], 6)];
    }
    $cache[$location] = $geo;
    if (!is_dir(dirname($cacheFile))) {
        @mkdir(dirname($cacheFile), 0750, true);
    }
    file_put_contents($cacheFile, json_encode($cache, JSON_UNESCAPED_UNICODE), LOCK_EX);
    return $geo;
}

function ics_geo_line(string $location, string $cacheFile): ?string
{
    $g = ics_geocode($location, $cacheFile);
    return $g ? "GEO:{$g['lat']};{$g['lon']}" : null;
}
