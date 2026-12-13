<?php
namespace App\Database\Migrations;
use PDO;

class CreateAnaaNominationSnapshotsTable {
    public function up(PDO $pdo): void {
        // The frozen ranking, generated once after nominations close. One row per shortlist candidate.
        // nomination_count is total submissions; distinct_members counts each member once. rank_position
        // is competition ranking (1, 2, 2, 4). qualifies is "inside the official limit with at least one
        // nomination"; is_cutoff_tie marks candidates tied across the limit line, all of whom advance.
        // official_limit is the limit that applied at generation. Never updated by the application.
        $pdo->exec("CREATE TABLE anaa_nomination_snapshots (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                edition_id BIGINT UNSIGNED NOT NULL,
                category_id BIGINT UNSIGNED NOT NULL,
                potential_nominee_id BIGINT UNSIGNED NOT NULL,
                nomination_count INT UNSIGNED NOT NULL,
                distinct_members INT UNSIGNED NOT NULL,
                rank_position SMALLINT UNSIGNED NOT NULL,
                official_limit SMALLINT UNSIGNED NOT NULL,
                qualifies TINYINT(1) NOT NULL DEFAULT 0,
                is_cutoff_tie TINYINT(1) NOT NULL DEFAULT 0,
                generated_by BIGINT UNSIGNED NULL,
                generated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_anaa_snapshots_candidate (category_id, potential_nominee_id),
                KEY idx_anaa_snapshots_rank (edition_id, category_id, rank_position),
                CONSTRAINT fk_anaa_snapshots_s_edition FOREIGN KEY (edition_id)
                    REFERENCES anaa_editions(id) ON DELETE RESTRICT,
                CONSTRAINT fk_anaa_snapshots_s_category FOREIGN KEY (category_id)
                    REFERENCES anaa_categories(id) ON DELETE RESTRICT,
                CONSTRAINT fk_anaa_snapshots_s_candidate FOREIGN KEY (potential_nominee_id)
                    REFERENCES anaa_potential_nominees(id) ON DELETE RESTRICT,
                CONSTRAINT fk_anaa_snapshots_s_user FOREIGN KEY (generated_by)
                    REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DROP TABLE IF EXISTS anaa_nomination_snapshots");
    }
}