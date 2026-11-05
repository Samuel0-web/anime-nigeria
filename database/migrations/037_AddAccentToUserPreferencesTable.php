<?php
namespace App\Database\Migrations;
use PDO;

class AddAccentToUserPreferencesTable {
    public function up(PDO $pdo): void {
        // NULL means "never chosen": PreferencesService::DEFAULT_ACCENT applies, and a one-time
        // import of this browser's earlier choice is allowed.
        $pdo->exec("ALTER TABLE user_preferences ADD COLUMN accent VARCHAR(16) NULL DEFAULT NULL AFTER timezone");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("ALTER TABLE user_preferences DROP COLUMN accent");
    }
}