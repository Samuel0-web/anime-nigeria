<?php
declare(strict_types=1);

/**
 * Removes expired, corrupted and orphaned files (and empty folders) from storage/cache.
 *
 *   php bin/cache-cleanup.php [--dry-run] [--verbose]
 *
 * Exit codes: 0 done, 1 cleanup failed (e.g. cache root missing), 2 bad usage.
 */

require_once __DIR__ . '/../vendor/autoload.php';

Dotenv\Dotenv::createImmutable(__DIR__ . '/..')->safeLoad();

define('ROOT_PATH', dirname(__DIR__));
define('PUBLIC_PATH', ROOT_PATH . '/public');
define('STORAGE_PATH', ROOT_PATH . '/storage');

$flags = array_slice($argv, 1);
$unknown = array_diff($flags, ['--dry-run', '--verbose']);

if ($unknown !== []) {
    fwrite(STDERR, 'Unknown option: ' . implode(' ', $unknown) . "\nUsage: php bin/cache-cleanup.php [--dry-run] [--verbose]\n");
    exit(2);
}

$dryRun = in_array('--dry-run', $flags, true);
$verbose = in_array('--verbose', $flags, true);

try {
    $report = (new App\Support\FileCache(STORAGE_PATH . '/cache'))->cleanup(dryRun: $dryRun);

    $dirs = count(array_filter($report['removed'], static fn (array $r): bool => $r['reason'] === 'empty-directory'));
    $files = count($report['removed']) - $dirs;

    fwrite(STDOUT, sprintf(
        "%s%s %d cache file(s) and %d empty folder(s); skipped %d; kept %d.\n",
        $dryRun ? '[dry run] ' : '',
        $dryRun ? 'Would remove' : 'Removed',
        $files,
        $dirs,
        count($report['skipped']),
        $report['kept']
    ));

    if ($verbose) {
        foreach (['removed', 'skipped'] as $bucket) {
            foreach ($report[$bucket] as $row) {
                fwrite(STDOUT, sprintf("  %-7s %-24s %s\n", $bucket, $row['reason'], $row['path']));
            }
        }
    }
} catch (Throwable $e) {
    App\Core\Logger::error($e);
    fwrite(STDERR, "Cache cleanup failed: {$e->getMessage()}\n");
    exit(1);
}