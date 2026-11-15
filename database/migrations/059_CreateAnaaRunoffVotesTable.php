<?php
namespace App\Database\Migrations;
use PDO;

class CreateAnaaRunoffVotesTable {
    public function up(PDO $pdo): void {
        // Runoff votes, stored apart from anaa_votes so original totals are never touched. One per member
        // and UTC day within a runoff, cumulative. The composite key to the runoff ballot means the
        // database refuses a vote for anyone who is not on it. Never deleted except by the ban
        // invalidation of a running edition.
        $pdo->exec("CREATE TABLE anaa_runoff_votes (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                edition_id BIGINT UNSIGNED NOT NULL,
                runoff_id BIGINT UNSIGNED NOT NULL,
                official_nominee_id BIGINT UNSIGNED NOT NULL,
                user_id BIGINT UNSIGNED NULL,
                vote_day DATE NOT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_anaa_runoff_votes_daily (runoff_id, user_id, vote_day),
                KEY idx_anaa_runoff_votes_tally (runoff_id, official_nominee_id),
                KEY idx_anaa_runoff_votes_user (edition_id, user_id),
                CONSTRAINT fk_anaa_runoff_votes_edition FOREIGN KEY (edition_id)
                    REFERENCES anaa_editions(id) ON DELETE RESTRICT,
                CONSTRAINT fk_anaa_runoff_votes_ballot FOREIGN KEY (runoff_id, official_nominee_id)
                    REFERENCES anaa_runoff_nominees(runoff_id, official_nominee_id) ON DELETE RESTRICT,
                CONSTRAINT fk_anaa_runoff_votes_user FOREIGN KEY (user_id)
                    REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DROP TABLE IF EXISTS anaa_runoff_votes");
    }
}