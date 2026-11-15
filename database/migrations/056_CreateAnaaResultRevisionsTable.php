<?php
namespace App\Database\Migrations;
use PDO;

class CreateAnaaResultRevisionsTable {
    public function up(PDO $pdo): void {
        // One row per computed outcome of an edition. A revision's numbers live in anaa_result_categories
        // and anaa_results and are never updated: a recalculation (runoff closed, ban invalidation)
        // writes a NEW revision and the old one stays as evidence. The only mutable columns here are the
        // confirmation stamp, written once to the revision that was reviewed. reason is initial,
        // runoff_closed or ban_invalidation; invalidation_id links the ban that caused a recalculation.
        $pdo->exec("CREATE TABLE anaa_result_revisions (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                edition_id BIGINT UNSIGNED NOT NULL,
                revision INT UNSIGNED NOT NULL,
                reason VARCHAR(30) NOT NULL,
                invalidation_id BIGINT UNSIGNED NULL,
                created_by BIGINT UNSIGNED NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                confirmed_at DATETIME NULL DEFAULT NULL,
                confirmed_by BIGINT UNSIGNED NULL,
                UNIQUE KEY uq_anaa_revisions_number (edition_id, revision),
                KEY idx_anaa_revisions_confirmed (edition_id, confirmed_at),
                CONSTRAINT fk_anaa_revisions_edition FOREIGN KEY (edition_id)
                    REFERENCES anaa_editions(id) ON DELETE RESTRICT,
                CONSTRAINT fk_anaa_revisions_invalidation FOREIGN KEY (invalidation_id)
                    REFERENCES anaa_vote_invalidations(id) ON DELETE RESTRICT,
                CONSTRAINT fk_anaa_revisions_creator FOREIGN KEY (created_by)
                    REFERENCES users(id) ON DELETE SET NULL,
                CONSTRAINT fk_anaa_revisions_confirmer FOREIGN KEY (confirmed_by)
                    REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DROP TABLE IF EXISTS anaa_result_revisions");
    }
}