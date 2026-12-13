<?php
namespace App\Database\Migrations;
use PDO;

class CreateNotificationsTable {
    public function up(PDO $pdo): void {
        $pdo->exec("CREATE TABLE notifications (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                user_id BIGINT UNSIGNED NOT NULL,
                type VARCHAR(40) NOT NULL,
                title VARCHAR(120) NOT NULL,
                description VARCHAR(255) NULL,
                icon VARCHAR(40) NOT NULL,
                accent VARCHAR(20) NOT NULL,
                url VARCHAR(500) NULL,
                cta_label VARCHAR(40) NULL,
                meta VARCHAR(64) NULL DEFAULT NULL,
                read_at TIMESTAMP NULL DEFAULT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_notifications_user_feed (user_id, id),
                INDEX idx_notifications_user_unread (user_id, read_at, id),
                INDEX idx_notifications_user_type (user_id, type, id),
                CONSTRAINT fk_notifications_user FOREIGN KEY (user_id)
                    REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DROP TABLE IF EXISTS notifications");
    }
}