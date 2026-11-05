<?php
namespace App\Database\Migrations;
use PDO;

class CreateAchievementsTable {
    public function up(PDO $pdo): void {
        $pdo->exec("CREATE TABLE achievements (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                slug VARCHAR(64) NOT NULL,
                name VARCHAR(100) NOT NULL,
                description VARCHAR(255) NOT NULL,
                story TEXT NULL,
                artwork_type ENUM('icon', 'svg', 'image') NOT NULL,
                artwork_value VARCHAR(80) NOT NULL,
                is_hidden TINYINT(1) NOT NULL DEFAULT 0,
                group_id BIGINT UNSIGNED NULL DEFAULT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_achievements_slug (slug),
                INDEX idx_achievements_group (group_id),
                CONSTRAINT fk_achievements_group FOREIGN KEY (group_id)
                    REFERENCES achievement_groups(id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DROP TABLE IF EXISTS achievements");
    }
}