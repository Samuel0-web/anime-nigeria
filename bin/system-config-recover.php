<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

use App\Services\AuditService;
use App\Services\SystemConfigService;

/**
 * Recovery for when the web flow can't be used (for example SMTP is broken, so an emailed code
 * can't be delivered). Server access is stronger than any web step-up, so none is asked for here.
 * Every use is written to the audit log.
 *
 *   php bin\system-config-recover.php maintenance-off   Turn maintenance mode off (message kept)
 *   php bin\system-config-recover.php smtp-reset        Remove saved SMTP settings (.env values apply)
 *   php bin\system-config-recover.php google-reset      Remove saved Google sign-in settings (.env values apply)
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script must be run from the command line.\n");
    exit(1);
}

$target = $argv[1] ?? '';
$service = SystemConfigService::make();

if ($target === 'maintenance-off') {
    $service->recoverMaintenanceOff();
} elseif ($target === 'smtp-reset') {
    $service->recoverSmtp();
} elseif ($target === 'google-reset') {
    $service->recoverGoogle();
} else {
    fwrite(STDERR, "Usage: php bin\\system-config-recover.php maintenance-off | smtp-reset | google-reset\n");
    exit(1);
}

AuditService::record('system_config.recovery', 'system_config',
    ['smtp-reset' => 'smtp', 'google-reset' => 'google_oauth'][$target] ?? 'maintenance',
    'success', ['target' => $target], ['id' => null, 'label' => 'Server console (CLI)', 'role' => null]);

echo "Done: {$target}\n";