<?php
// Serves the event images from our own host, for importers that are blocked by the source websites.

const IMAGE_UA = 'Mozilla/5.0 (X11; Linux x86_64; rv:128.0) Gecko/20100101 Firefox/128.0';
const IMAGE_EXTENSIONS = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp', 'image/avif' => 'avif'];
const IMAGE_RECHECK_SECONDS = 7 * 86400; // for images whose server gives no ETag / Last-Modified

function ics_fold_line(string $line): string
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

// Downloads $url into $imagesDir/<sha1(url)>.<ext> (conditional request when already stored) and
// returns the file name, or null if the image is not available.
function mirror_image(string $url, string $imagesDir, string $metaDir): ?string
{
    $key = sha1($url);
    $metaFile = "$metaDir/$key.json";
    $meta = is_file($metaFile) ? (json_decode(file_get_contents($metaFile), true) ?: []) : [];
    $name = isset($meta['ext']) ? "$key.{$meta['ext']}" : null;
    $stored = $name && is_file("$imagesDir/$name");

    if ($stored && empty($meta['etag']) && empty($meta['modified']) && time() - filemtime("$imagesDir/$name") < IMAGE_RECHECK_SECONDS) {
        return $name;
    }

    $headers = [];
    if ($stored && !empty($meta['etag'])) {
        $headers[] = 'If-None-Match: ' . $meta['etag'];
    }
    if ($stored && !empty($meta['modified'])) {
        $headers[] = 'If-Modified-Since: ' . $meta['modified'];
    }
    $responseHeaders = [];
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 60,
        CURLOPT_USERAGENT => IMAGE_UA, CURLOPT_HTTPHEADER => $headers,
        CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$responseHeaders) {
            if (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $responseHeaders[strtolower(trim($k))] = trim($v);
            }
            return strlen($line);
        },
    ]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    if ($code === 304 && $stored) {
        touch("$imagesDir/$name");
        return $name;
    }
    $type = strtolower(trim(explode(';', $responseHeaders['content-type'] ?? '')[0]));
    if ($code !== 200 || $body === false || !isset(IMAGE_EXTENSIONS[$type])) {
        return $stored ? $name : null;
    }

    $ext = IMAGE_EXTENSIONS[$type];
    if ($stored && $meta['ext'] !== $ext) {
        unlink("$imagesDir/$name");
    }
    $name = "$key.$ext";
    file_put_contents("$imagesDir/$name", $body);
    file_put_contents($metaFile, json_encode([
        'ext' => $ext, 'etag' => $responseHeaders['etag'] ?? null, 'modified' => $responseHeaders['last-modified'] ?? null,
    ]));
    return $name;
}

// Replaces the http(s) URL of every ATTACH property by "$baseUrl/images/<file>" and returns the calendar.
function mirror_calendar_images(string $ics, string $baseUrl, string $imagesDir, string $metaDir): string
{
    foreach ([$imagesDir, $metaDir] as $dir) {
        if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
            throw new RuntimeException("cannot create $dir");
        }
    }
    $lines = preg_split('/\r?\n/', preg_replace("/\r?\n[ \t]/", '', $ics));
    $names = [];
    $out = '';
    foreach ($lines as $line) {
        if ($line === '') {
            continue;
        }
        if (preg_match('/^(ATTACH(?:;[^:]*)?):(https?:\/\/.+)$/', $line, $m)) {
            $url = $m[2];
            $names[$url] ??= mirror_image($url, $imagesDir, $metaDir);
            if ($names[$url]) {
                $line = $m[1] . ':' . rtrim($baseUrl, '/') . '/images/' . $names[$url];
            }
        }
        $out .= ics_fold_line($line);
    }
    return $out;
}
