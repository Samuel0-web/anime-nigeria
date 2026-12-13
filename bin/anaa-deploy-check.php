<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script must be run from the command line.\n");
    exit(1);
}

require_once __DIR__ . '/../vendor/autoload.php';

Dotenv\Dotenv::createImmutable(__DIR__ . '/..')->safeLoad();

define('ROOT_PATH', dirname(__DIR__));
define('PUBLIC_PATH', ROOT_PATH . '/public');
define('STORAGE_PATH', ROOT_PATH . '/storage');

use App\Database\AnaaTriggers;
use App\Database\Database;
use App\Models\AnaaProtectionEvent;
use App\Core\Config;
use App\Models\AnaaOutbox;
use App\Services\Awards\CommsSender;
use App\Services\Awards\DailyWindow;

// php bin/anaa-deploy-check.php            reports the state, exits 1 if protection is missing
// php bin/anaa-deploy-check.php --install  (re)installs the triggers and records it

$pdo = Database::connection();
$events = new AnaaProtectionEvent($pdo);
$say = static fn (string $mark, string $text) => fwrite($mark === 'FAIL' ? STDERR : STDOUT, "  {$mark}  {$text}" . PHP_EOL);
$variable = static function (string $name) use ($pdo): string {
    $row = $pdo->query("SHOW VARIABLES LIKE '{$name}'")->fetch(PDO::FETCH_NUM);
    return $row ? (string) $row[1] : 'n/a';
};

echo 'ANAA database protection check' . PHP_EOL;
echo '  Database: ' . $pdo->query('SELECT VERSION()')->fetchColumn()
    . ', log_bin=' . $variable('log_bin') . ', log_bin_trust_function_creators=' . $variable('log_bin_trust_function_creators') . PHP_EOL;

$probe = AnaaTriggers::probe($pdo);
$probe === null
    ? $say('PASS', 'this database account can create triggers')
    : $say('FAIL', "this database account cannot create triggers: MySQL error {$probe['code']}: {$probe['message']}");

if (in_array('--install', $argv, true)) {
    if ($probe !== null) {
        $say('FAIL', 'not installing: fix the error above first.');
        exit(1);
    }

    try {
        $count = AnaaTriggers::install($pdo);
        $events->record('triggers_installed', null, null, "{$count} triggers (deploy check)");
        $say('PASS', "installed {$count} triggers and recorded it");
        exit(0);
    } catch (PDOException $e) {
        $say('FAIL', 'install failed: ' . AnaaTriggers::describe($e));
        exit(1);
    }
}

$status = AnaaTriggers::status($pdo);
$installed = $status['expected'] - count($status['missing']);

if ($status['state'] === 'protected') {
    $say('PASS', "all {$status['expected']} protection triggers are installed");
} else {
    $say('FAIL', "{$installed} of {$status['expected']} protection triggers are installed; missing: "
        . implode(', ', array_slice($status['missing'], 0, 8)) . (count($status['missing']) > 8 ? ', ...' : ''));
    $say('FAIL', $status['state'] === 'skipped'
        ? 'a deployment skipped them on purpose (see the record below). Completed editions are protected by the application only.'
        : 'nothing records why. Run: php bin/anaa-deploy-check.php --install');
}

$last = $status['last_event'];

if ($last !== null) {
    echo "  Latest record: {$last['event']} at {$last['created_at']}"
        . ($last['reason'] ? " | reason: {$last['reason']}" : '')
        . ($last['db_error'] ? " | database error: {$last['db_error']}" : '') . PHP_EOL;
}

// ---- The communications dispatcher. Informational: it never changes the exit code, which is about protection.
echo PHP_EOL . 'ANAA communications dispatcher' . PHP_EOL;
$limits = CommsSender::envLimits();
$campaign = max(0, $limits['daily'] - $limits['reserved']);
$defaults = Config::get('ANAA_MAIL_DAILY_LIMIT', '') === '' ? ' (defaults: ANAA_MAIL_* is not set in .env)' : '';
$say('INFO', "mail caps: {$limits['daily']} a day in total, {$limits['reserved']} kept for security emails, so award emails may use {$campaign} in any rolling 24 hours, {$limits['per_run']} per run{$defaults}");

if ($campaign <= 0) {
    $say('WARN', 'the campaign budget is 0 (ANAA_MAIL_RESERVED must be lower than ANAA_MAIL_DAILY_LIMIT): no award email will be sent');
}

try {
    $now = DailyWindow::now();
    $at = $now->format(DailyWindow::DATETIME_FORMAT);
    $outbox = new AnaaOutbox($pdo);
    $sent24 = $outbox->sentSince('email', $now->modify('-24 hours')->format(DailyWindow::DATETIME_FORMAT));
    $say('INFO', "award emails sent in the last 24 hours: {$sent24} of {$campaign}; due and waiting: " . $outbox->dueCount('email', $at));

    $planned = (int) $pdo->query('SELECT COALESCE(UNIX_TIMESTAMP(MAX(created_at)), 0) FROM anaa_dispatches')->fetchColumn();
    $delivered = $pdo->query("SELECT MAX(sent_at) FROM anaa_outbox WHERE status = 'sent'")->fetchColumn();
    $say('INFO', 'latest message planned: ' . ($planned > 0 ? gmdate('Y-m-d H:i:s', $planned) . ' UTC' : 'none yet')
        . '; latest delivered: ' . ($delivered ? $delivered . ' UTC' : 'none yet'));

    $oldestDue = static function (string $channel) use ($pdo, $at, $now): ?int {
        $stmt = $pdo->prepare("SELECT MIN(next_attempt_at) FROM anaa_outbox WHERE status = 'pending' AND channel = :channel AND next_attempt_at <= :now");
        $stmt->execute([':channel' => $channel, ':now' => $at]);
        $oldest = $stmt->fetchColumn();

        return $oldest ? max(0, intdiv($now->getTimestamp() - DailyWindow::parse((string) $oldest)->getTimestamp(), 60)) : null;
    };

    $inApp = $oldestDue('in_app');
    $email = $oldestDue('email');
    $budgetLeft = max(0, $campaign - $sent24) > 0;
    $stuck = false;

    if ($inApp !== null && $inApp > 10) {
        $say('WARN', "in-app messages have been waiting for {$inApp} minutes: the dispatcher does not seem to be running (is the cron installed?)");
        $stuck = true;
    }

    if ($email !== null && $email > 10) {
        if ($budgetLeft) {
            $say('WARN', "emails have been waiting for {$email} minutes with budget left: the dispatcher does not seem to be running (is the cron installed?)");
            $stuck = true;
        } else {
            $say('INFO', "emails are waiting for the daily budget to free up ({$email} minutes so far). That is expected.");
        }
    }

    $stuck || $say('PASS', 'nothing is waiting longer than it should');
    $say('INFO', 'no run heartbeat is recorded, so a dispatcher that is not running can only be noticed once messages are waiting');
} catch (PDOException $e) {
    $say('WARN', 'the communications tables were not found. Run composer migrate.');
}

exit($status['state'] === 'protected' ? 0 : 1);