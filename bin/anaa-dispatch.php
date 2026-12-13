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

use App\Core\Config;
use App\Core\Logger;
use App\Database\Database;
use App\Services\Awards\CommsSender;
use App\Services\Awards\CommsService;
use App\Services\Awards\VoteIntegrityService;

// php bin/anaa-dispatch.php            run once (this is what cron does every minute)
// php bin/anaa-dispatch.php --dry-run  show what would be planned right now and write nothing
if (in_array('--dry-run', $argv, true)) {
    try {
        $intents = CommsService::make()->preview();
        fwrite(STDOUT, $intents === [] ? "Nothing is due.\n" : "Due now (nothing was written):\n");

        foreach ($intents as $i) {
            fwrite(STDOUT, sprintf("  %-22s %-34s %-8s due %s  %s\n", $i['kind'], $i['key'], $i['audience'], $i['due_at'],
                $i['skip_reason'] === null ? 'SEND' : 'skip: ' . $i['skip_reason']));
        }

        exit(0);
    } catch (Throwable $e) {
        Logger::error($e);
        fwrite(STDERR, "Dry run failed: {$e->getMessage()}\n");
        exit(1);
    }
}

$pdo = Database::connection();
$lock = 'anaa_dispatch:' . substr(md5((string) Config::get('DB_DATABASE', '')), 0, 12);
$stmt = $pdo->prepare('SELECT GET_LOCK(?, 0)');
$stmt->execute([$lock]);

if ((int) $stmt->fetchColumn() !== 1) {
    exit(0); // the previous run is still going
}

$errors = 0;
$sweep = ['processed' => 0, 'failed' => 0];
$tick = ['planned' => 0, 'queued' => 0, 'skipped' => 0, 'staff' => 0, 'outbox_rows' => 0];
$sent = ['in_app_sent' => 0, 'email_sent' => 0, 'skipped' => 0, 'expired' => 0, 'retried' => 0, 'failed' => 0, 'deferred' => 0, 'breaker' => false];

// Each step is independent: a problem in one never stops the others.
foreach ([
    'ban sweep' => function () use (&$sweep): void { $sweep = VoteIntegrityService::make()->sweep(); },
    'planning' => function () use (&$tick): void { $tick = CommsService::make()->tick(); },
    'sending' => function () use (&$sent): void { $sent = CommsSender::make()->run(); },
] as $name => $step) {
    try {
        $step();
    } catch (Throwable $e) {
        $errors++;
        Logger::error($e);
        fwrite(STDERR, '[' . gmdate('Y-m-d H:i:s') . " UTC] {$name} failed: {$e->getMessage()}\n");
    }
}

$pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);

if ($sweep['processed'] + $sweep['failed'] + $tick['planned'] + $sent['in_app_sent'] + $sent['email_sent'] + $sent['skipped'] + $sent['retried'] + $sent['failed'] > 0 || $sent['breaker']) {
    fwrite(STDOUT, sprintf("[%s UTC] sweep %d (failed %d); planned %d (queued %d, skipped %d, staff %d, rows %d); sent %d email, %d in-app; skipped %d (expired %d), retried %d, failed %d, waiting %d%s\n",
        gmdate('Y-m-d H:i:s'), $sweep['processed'], $sweep['failed'], $tick['planned'], $tick['queued'], $tick['skipped'], $tick['staff'],
        $tick['outbox_rows'], $sent['email_sent'], $sent['in_app_sent'], $sent['skipped'], $sent['expired'], $sent['retried'], $sent['failed'],
        $sent['deferred'], $sent['breaker'] ? '; stopped early after repeated send failures' : ''));
}

exit($errors > 0 || $sweep['failed'] > 0 ? 1 : 0);