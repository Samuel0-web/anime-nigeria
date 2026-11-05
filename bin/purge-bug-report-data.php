<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ . '/../vendor/autoload.php';

Dotenv\Dotenv::createImmutable(__DIR__ . '/..')->safeLoad();

define('ROOT_PATH', dirname(__DIR__));
define('PUBLIC_PATH', ROOT_PATH . '/public');
define('STORAGE_PATH', ROOT_PATH . '/storage');

try {
    $r = App\Services\BugReportRetentionService::make()->purgeExpired();
    fwrite(STDOUT, "Cleared {$r['reports']} bug report(s), deleted {$r['files']} screenshot(s), {$r['failed']} failed.\n");
    exit($r['failed'] > 0 ? 1 : 0);
} catch (Throwable $e) {
    App\Core\Logger::error($e);
    fwrite(STDERR, "Bug report cleanup failed: {$e->getMessage()}\n");
    exit(1);
}