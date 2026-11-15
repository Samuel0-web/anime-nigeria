<?php
namespace App\Database\Migrations;

use App\Database\AnaaTriggers;
use App\Models\AnaaProtectionEvent;
use PDO;

class InstallAnaaProtectionTriggers {
    public function up(PDO $pdo): void {
        $mode = strtolower(AnaaTriggers::env('ANAA_TRIGGERS'));
        $reason = AnaaTriggers::env('ANAA_TRIGGERS_SKIP_REASON');

        // Checked before anything touches the database.
        if (!in_array($mode, ['', 'install', 'skip'], true)) {
            throw new \RuntimeException("ANAA_TRIGGERS must be empty or 'skip' (found '{$mode}'). Nothing was changed.");
        }

        if ($mode === 'skip' && mb_strlen($reason) < 10) {
            throw new \RuntimeException('ANAA_TRIGGERS=skip needs ANAA_TRIGGERS_SKIP_REASON in .env (at least 10 characters) '
                . 'saying why the protection cannot be installed. Nothing was changed.');
        }

        $events = new AnaaProtectionEvent($pdo);

        try {
            $count = AnaaTriggers::install($pdo);
            $events->record('triggers_installed', null, null, "{$count} triggers");

            if ($mode === 'skip') {
                fwrite(STDERR, PHP_EOL . 'NOTE: ANAA_TRIGGERS=skip was set, but the triggers installed fine, so they are in place. '
                    . 'Remove the setting from .env.' . PHP_EOL);
            }

            return;
        } catch (\PDOException $e) {
            $error = AnaaTriggers::describe($e);

            if ($mode !== 'skip') {
                throw new \RuntimeException("The ANAA protection triggers could not be installed. {$error}. "
                    . 'If this host cannot create triggers, set ANAA_TRIGGERS=skip and ANAA_TRIGGERS_SKIP_REASON in .env '
                    . 'and run the migration again. That choice is recorded and shown as a permanent warning on the Awards dashboard.', 0, $e);
            }

            $events->record('triggers_skipped', $reason, $error);
            fwrite(STDERR, PHP_EOL . 'WARNING: the ANAA protection triggers were NOT installed. ' . $error . PHP_EOL
                . '         Reason given: ' . $reason . PHP_EOL
                . '         Completed editions are protected by the application only. This is recorded and the Awards dashboard will warn.' . PHP_EOL
                . '         When the host allows it, run: php bin/anaa-deploy-check.php --install' . PHP_EOL);
        }
    }

    public function down(PDO $pdo): void {
        AnaaTriggers::drop($pdo);
    }
}