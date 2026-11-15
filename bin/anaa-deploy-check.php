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

exit($status['state'] === 'protected' ? 0 : 1);