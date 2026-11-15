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
    $result = App\Services\DeletedAccountPurgeService::make()->purgeExpired();
    fwrite(STDOUT, "Permanently removed {$result['users']} deleted account(s), deleted {$result['avatars']} avatar(s), kept {$result['skipped_protected']} that voted in a running awards edition, {$result['failed']} failed.\n");
    exit($result['failed'] > 0 ? 1 : 0);
} catch (Throwable $e) {
    App\Core\Logger::error($e);
    fwrite(STDERR, "Deleted account purge failed: {$e->getMessage()}\n");
    exit(1);
}