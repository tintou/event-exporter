<?php
// Usage: php bin/update.php [<site>|--all]   (default: --all)
// Writes public/<site>.ics (suitable for system cron).

require dirname(__DIR__) . '/lib/update.php';

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$root = dirname(__DIR__);

$arg = $argv[1] ?? '--all';
$sites = $arg === '--all' ? SITES : [$arg];
if (array_diff($sites, SITES)) {
    fwrite(STDERR, "usage: php bin/update.php [<site>|--all]\nsites: " . implode(', ', SITES) . "\n");
    exit(2);
}

if (count($sites) > 1) {
    // Each export.php declares the same global functions, so isolate sites in separate processes.
    $status = 0;
    foreach ($sites as $site) {
        passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($site), $code);
        $status = $code ? 1 : $status;
    }
    exit($status);
}

exit(run_cli_update($root, $sites[0]));
