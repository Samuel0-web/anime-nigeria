<?php
declare(strict_types=1);

// Usage: php database/seeders/install-achievements.php
// Installs/updates the achievement CATALOGUE (groups and definitions) from database/seeders/data/achievements.php.
// Idempotent. Never grants awards, never deletes anything. Run one instance at a time.

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

require_once __DIR__ . '/../../vendor/autoload.php';

Dotenv\Dotenv::createImmutable(__DIR__ . '/../..')->safeLoad();

define('ROOT_PATH', dirname(__DIR__, 2));
define('PUBLIC_PATH', ROOT_PATH . '/public');
define('STORAGE_PATH', ROOT_PATH . '/storage');

use App\Core\Logger;
use App\Services\AchievementService;

try {
    $catalogue = require __DIR__ . '/data/achievements.php';
    $report = AchievementService::make()->syncDefinitions($catalogue);
} catch (\InvalidArgumentException $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL . 'Nothing was changed.' . PHP_EOL);
    exit(1);
} catch (\Throwable $e) {
    Logger::error($e);
    fwrite(STDERR, 'FAILED: ' . get_class($e) . ': ' . $e->getMessage() . PHP_EOL
        . 'The sync is transactional, so nothing was changed. (Have migrations 024-026 been run?)' . PHP_EOL);
    exit(1);
}

foreach (['groups', 'definitions'] as $kind) {
    $r = $report[$kind];
    echo ucfirst($kind) . ": created {$r['created']}, updated {$r['updated']}, unchanged {$r['unchanged']}" . PHP_EOL;

    if ($r['orphans']) {
        echo "  In the database but not in the data file (left untouched): " . implode(', ', $r['orphans']) . PHP_EOL;
    }
}

foreach ($report['warnings'] as $warning) {
    echo 'Warning: ' . $warning . PHP_EOL;
}

echo 'Done. No awards were created or changed.' . PHP_EOL;