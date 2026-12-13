<?php
namespace App\Database\Migrations;
use PDO;

class CreateSystemSettingsTable {
    public function up(PDO $pdo): void {
        // A fixed set of sections, not a general key/value store: the ENUM is the allow-list.
        // `settings` holds the non-secret values as JSON. `secret` holds the one credential for
        // the section (SMTP password / Google client secret), encrypted with APP_KEY, and is never
        // returned to a browser. google_oauth and maintenance are used by later batches.
        $pdo->exec("CREATE TABLE system_settings (
                section ENUM('smtp', 'google_oauth', 'maintenance') NOT NULL PRIMARY KEY,
                settings TEXT NOT NULL,
                secret TEXT NULL,
                updated_by BIGINT UNSIGNED NULL,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                CONSTRAINT fk_system_settings_user FOREIGN KEY (updated_by)
                    REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DROP TABLE IF EXISTS system_settings");
    }
}