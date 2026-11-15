<?php
namespace App\Database\Migrations;
use PDO;

class AddClosedEarlyReasonToAnaaRunoffsTable {
    public function up(PDO $pdo): void {
        // Why an administrator ended a runoff before its scheduled close (10 to 500 characters, required
        // by the application). closed_early_at and closed_early_by already exist.
        $pdo->exec("ALTER TABLE anaa_runoffs ADD COLUMN closed_early_reason VARCHAR(500) NULL AFTER closed_early_by");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("ALTER TABLE anaa_runoffs DROP COLUMN closed_early_reason");
    }
}