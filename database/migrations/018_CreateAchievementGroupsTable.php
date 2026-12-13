<?php
namespace App\Database\Migrations;
use PDO;

class CreateAchievementGroupsTable {
    public function up(PDO $pdo): void {
        $pdo->exec("CREATE TABLE achievement_groups (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                group_key VARCHAR(40) NOT NULL,
                name VARCHAR(100) NOT NULL,
                description VARCHAR(255) NULL,
                artwork_type ENUM('icon', 'svg', 'image') NULL DEFAULT NULL,
                artwork_value VARCHAR(80) NULL DEFAULT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_achievement_groups_group_key (group_key)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
    }

    // The runner (database/migrate.php) never calls down(); it exists for manual rollback.
    public function down(PDO $pdo): void {
        $pdo->exec("DROP TABLE IF EXISTS achievement_groups");
    }
}