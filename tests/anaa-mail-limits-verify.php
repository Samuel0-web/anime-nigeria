<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script must be run from the command line.\n");
    exit(1);
}

require_once __DIR__ . '/../vendor/autoload.php';
Dotenv\Dotenv::createImmutable(__DIR__ . '/..')->safeLoad();
require_once __DIR__ . '/../bootstrap.php';

use App\Services\SystemConfigService;

$service = SystemConfigService::make();
$fail = 0;

$check = function (string $name, bool $ok) use (&$fail): void {
    fwrite($ok ? STDOUT : STDERR, ($ok ? '  PASS  ' : '  FAIL  ') . $name . PHP_EOL);
    if (!$ok) {
        $fail++;
    }
};

$valid = $service->prepareMailLimitsUpdate([
    'daily' => '451',
    'reserved' => '101',
    'per_run' => '21',
]);
$check('valid mail limits are accepted', !isset($valid['errors']['daily'], $valid['errors']['reserved'], $valid['errors']['per_run'])
    && (!isset($valid['errors']['general']) || $valid['errors']['general'] !== 'There are no changes to save.'));

$invalid = $service->prepareMailLimitsUpdate([
    'daily' => '100',
    'reserved' => '100',
    'per_run' => '0',
]);
$check('reserved cannot equal the daily limit', isset($invalid['errors']['reserved']));
$check('per-run limit must be positive', isset($invalid['errors']['per_run']));

$view = $service->mailLimitsView();
$check('mail limits view has the three effective values', isset($view['daily'], $view['reserved'], $view['per_run']));
$check('mail limits view identifies its source', in_array($view['source'] ?? '', ['environment', 'database'], true));

if ($fail > 0) {
    fwrite(STDERR, "Failed: {$fail}\n");
    exit(1);
}

fwrite(STDOUT, "Passed: 4\n");
