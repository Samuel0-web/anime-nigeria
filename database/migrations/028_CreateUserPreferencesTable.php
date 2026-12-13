<?php
namespace App\Database\Migrations;
use PDO;

class CreateUserPreferencesTable {
    public function up(PDO $pdo): void {
        // One row per user, created on first save. No row means defaults.
        // timezone NULL means "not chosen": PreferencesService::DEFAULT_TIMEZONE applies,
        // so the default lives in one place only.
        $pdo->exec("CREATE TABLE user_preferences (
                user_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
                timezone VARCHAR(64) NULL DEFAULT NULL,
                accent VARCHAR(16) NULL DEFAULT NULL,
                notifications_enabled BOOLEAN NOT NULL DEFAULT TRUE,
                optional_emails_enabled BOOLEAN NOT NULL DEFAULT TRUE,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                CONSTRAINT fk_user_preferences_user FOREIGN KEY (user_id)
                    REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DROP TABLE IF EXISTS user_preferences");
    }
}