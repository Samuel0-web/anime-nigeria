<?php
namespace App\Database\Migrations;
use PDO;

class CreateUserAchievementsTable {
    public function up(PDO $pdo): void {
        // earned_at has an explicit DEFAULT, so MySQL does not add ON UPDATE to it.
        // The unique key is what prevents duplicate awards, including concurrent ones.
        $pdo->exec("CREATE TABLE user_achievements (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                user_id BIGINT UNSIGNED NOT NULL,
                achievement_id BIGINT UNSIGNED NOT NULL,
                earned_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_user_achievements_user_achievement (user_id, achievement_id),
                INDEX idx_user_achievements_user_earned (user_id, earned_at),
                INDEX idx_user_achievements_achievement (achievement_id),
                CONSTRAINT fk_user_achievements_user FOREIGN KEY (user_id)
                    REFERENCES users(id) ON DELETE CASCADE,
                CONSTRAINT fk_user_achievements_achievement FOREIGN KEY (achievement_id)
                    REFERENCES achievements(id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DROP TABLE IF EXISTS user_achievements");
    }
}