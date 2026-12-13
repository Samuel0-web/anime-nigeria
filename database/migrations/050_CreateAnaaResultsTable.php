<?php
namespace App\Database\Migrations;
use PDO;

class CreateAnaaResultsTable {
    public function up(PDO $pdo): void {
        // The numbers: one row per nominee per revision and stage. stage original reads anaa_votes;
        // stage runoff (runoff_id set) reads anaa_runoff_votes and covers only the runoff ballot. percent
        // is that stage's votes over the category's total in that stage, rounded to 2 places and stored,
        // so history never depends on recalculation. margin is the leader's lead over second place
        // (0 when tied, NULL for everyone else). Never updated once written.
        $pdo->exec("CREATE TABLE anaa_results (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                revision_id BIGINT UNSIGNED NOT NULL,
                category_id BIGINT UNSIGNED NOT NULL,
                stage VARCHAR(10) NOT NULL,
                runoff_id BIGINT UNSIGNED NULL,
                official_nominee_id BIGINT UNSIGNED NOT NULL,
                votes INT UNSIGNED NOT NULL,
                distinct_voters INT UNSIGNED NOT NULL,
                rank_position SMALLINT UNSIGNED NOT NULL,
                percent DECIMAL(5,2) NOT NULL,
                margin INT UNSIGNED NULL,
                UNIQUE KEY uq_anaa_results_nominee (revision_id, stage, official_nominee_id),
                KEY idx_anaa_results_rank (revision_id, category_id, stage, rank_position),
                CONSTRAINT fk_anaa_results_revision FOREIGN KEY (revision_id)
                    REFERENCES anaa_result_revisions(id) ON DELETE RESTRICT,
                CONSTRAINT fk_anaa_results_nominee FOREIGN KEY (category_id, official_nominee_id)
                    REFERENCES anaa_official_nominees(category_id, id) ON DELETE RESTRICT,
                CONSTRAINT fk_anaa_results_runoff FOREIGN KEY (runoff_id)
                    REFERENCES anaa_runoffs(id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DROP TABLE IF EXISTS anaa_results");
    }
}