<?php
namespace App\Database\Migrations;
use PDO;

class CreateAnaaVotesTable {
    public function up(PDO $pdo): void {
        // One row per member, category and UTC day: the original vote. vote_day is the UTC date, written
        // by the application from DailyWindow. The UNIQUE key is the real guard against double votes;
        // a concurrent duplicate fails here and the category stays locked until the next UTC day. Each
        // day is its own record and counts cumulatively. The composite key to official nominees means a
        // vote can only name a nominee of its own category. user_id is SET NULL so counts survive an
        // account purge. Runoff votes live in anaa_runoff_votes, never here.
        $pdo->exec("CREATE TABLE anaa_votes (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                edition_id BIGINT UNSIGNED NOT NULL,
                category_id BIGINT UNSIGNED NOT NULL,
                official_nominee_id BIGINT UNSIGNED NOT NULL,
                user_id BIGINT UNSIGNED NULL,
                vote_day DATE NOT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_anaa_votes_daily (edition_id, category_id, user_id, vote_day),
                KEY idx_anaa_votes_tally (category_id, official_nominee_id),
                KEY idx_anaa_votes_user (user_id, edition_id),
                CONSTRAINT fk_anaa_votes_edition FOREIGN KEY (edition_id)
                    REFERENCES anaa_editions(id) ON DELETE RESTRICT,
                CONSTRAINT fk_anaa_votes_category FOREIGN KEY (category_id)
                    REFERENCES anaa_categories(id) ON DELETE RESTRICT,
                CONSTRAINT fk_anaa_votes_nominee FOREIGN KEY (category_id, official_nominee_id)
                    REFERENCES anaa_official_nominees(category_id, id) ON DELETE RESTRICT,
                CONSTRAINT fk_anaa_votes_user FOREIGN KEY (user_id)
                    REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DROP TABLE IF EXISTS anaa_votes");
    }
}