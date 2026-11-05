<?php
namespace App\Database\Migrations;
use PDO;

class CreateHelpArticleFeedbackTable {
    public function up(PDO $pdo): void {
        // One row per member per article; re-voting updates it. Deleted with the article or the account.
        $pdo->exec("CREATE TABLE help_article_feedback (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                article_id BIGINT UNSIGNED NOT NULL,
                user_id BIGINT UNSIGNED NOT NULL,
                helpful BOOLEAN NOT NULL,
                comment VARCHAR(1000) NULL DEFAULT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_help_feedback_member (article_id, user_id),
                CONSTRAINT fk_help_feedback_article FOREIGN KEY (article_id)
                    REFERENCES help_articles(id) ON DELETE CASCADE,
                CONSTRAINT fk_help_feedback_user FOREIGN KEY (user_id)
                    REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DROP TABLE IF EXISTS help_article_feedback");
    }
}