<?php
// Shared update logic of bin/update.php.

require_once __DIR__ . '/images.php';

const SITES = ['ville-bondoufle.fr', 'grandparissud.fr', 'valessonne.fr', 'evrycourcouronnes.fr', 'ville-lisses.fr'];

// CLI update of one site, with locking. Returns the exit status.
function run_cli_update(string $root, string $site): int
{
    $cacheDir = "$root/cache";
    try {
        $lock = acquire_lock($cacheDir, $site);
        if (!$lock) {
            fwrite(STDERR, "$site: an update is already running\n");
            return 1;
        }
        $n = update_site($root, $site, $cacheDir, "$root/public");
        fwrite(STDERR, "$site: updated, $n events\n");
        flock($lock, LOCK_UN);
        return 0;
    } catch (Throwable $e) {
        fwrite(STDERR, "$site: failed: " . $e->getMessage() . "\n");
        return 1;
    }
}

// Takes the per-site lock, or returns null if an update is already running.
function acquire_lock(string $cacheDir, string $site)
{
    if (!is_dir($cacheDir) && !mkdir($cacheDir, 0750, true)) {
        throw new RuntimeException('cannot create cache dir');
    }
    $lock = fopen("$cacheDir/$site.lock", 'c');
    return $lock && flock($lock, LOCK_EX | LOCK_NB) ? $lock : null;
}

// Rebuilds the calendar and atomically replaces $outDir/<site>.ics. Returns the event count.
function update_site(string $root, string $site, string $cacheDir, string $outDir): int
{
    require_once "$root/$site/export.php";
    [$ics, $stats] = build_calendar("$cacheDir/$site.json");
    if ($stats['written'] === 0) {
        throw new RuntimeException('no event found, keeping the previous file');
    }
    if (!is_dir($outDir) && !mkdir($outDir, 0755, true)) {
        throw new RuntimeException('cannot create output dir');
    }
    // With PAGES_URL set, images are copied to $outDir/images and the feed points to them.
    if ($pagesUrl = getenv('PAGES_URL')) {
        $ics = mirror_calendar_images($ics, $pagesUrl, "$outDir/images", "$cacheDir/images");
    }
    $tmp = tempnam($outDir, '.tmp-');
    file_put_contents($tmp, $ics);
    chmod($tmp, 0644);
    rename($tmp, "$outDir/$site.ics"); // atomic: readers never see a partial file
    return $stats['written'];
}
