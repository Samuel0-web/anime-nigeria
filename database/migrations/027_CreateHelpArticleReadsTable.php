<?php
namespace App\Database\Migrations;
use PDO;

class CreateHelpArticleReadsTable {
    public function up(PDO $pdo): void {
        // One row per article, member and UTC day. seconds only ever grows from SERVER-measured time.
        $pdo->exec("CREATE TABLE help_article_reads (
                article_id BIGINT UNSIGNED NOT NULL,
                user_id BIGINT UNSIGNED NOT NULL,
                read_date DATE NOT NULL,
                seconds SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                qualified BOOLEAN NOT NULL DEFAULT FALSE,
                last_beat_at TIMESTAMP NULL DEFAULT NULL,
                PRIMARY KEY (article_id, user_id, read_date),
                KEY idx_help_reads_popular (qualified, read_date, article_id),
                KEY idx_help_reads_date (read_date),
                CONSTRAINT fk_help_reads_article FOREIGN KEY (article_id)
                    REFERENCES help_articles(id) ON DELETE CASCADE,
                CONSTRAINT fk_help_reads_user FOREIGN KEY (user_id)
                    REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DROP TABLE IF EXISTS help_article_reads");
    }
}