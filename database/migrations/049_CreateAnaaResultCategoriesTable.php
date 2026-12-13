<?php
namespace App\Database\Migrations;
use PDO;

class CreateAnaaResultCategoriesTable {
    public function up(PDO $pdo): void {
        // One row per category in a revision. outcome is winner (a single leader), tie (tied for first,
        // including zero votes), runoff_pending, runoff_winner or runoff_tie. leader_nominee_id is set
        // only when there is exactly one leader. needs_review is a fact about this revision (a tie or
        // runoff status changed compared with the previous one); it is never updated. Resolution of a
        // review happens in anaa_runoffs and in confirming a later revision.
        $pdo->exec("CREATE TABLE anaa_result_categories (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                revision_id BIGINT UNSIGNED NOT NULL,
                category_id BIGINT UNSIGNED NOT NULL,
                total_votes INT UNSIGNED NOT NULL,
                distinct_voters INT UNSIGNED NOT NULL,
                outcome VARCHAR(20) NOT NULL,
                leader_nominee_id BIGINT UNSIGNED NULL,
                needs_review TINYINT(1) NOT NULL DEFAULT 0,
                review_note VARCHAR(255) NULL,
                UNIQUE KEY uq_anaa_result_categories (revision_id, category_id),
                KEY idx_anaa_result_categories_category (category_id),
                CONSTRAINT fk_anaa_result_categories_revision FOREIGN KEY (revision_id)
                    REFERENCES anaa_result_revisions(id) ON DELETE RESTRICT,
                CONSTRAINT fk_anaa_result_categories_category FOREIGN KEY (category_id)
                    REFERENCES anaa_categories(id) ON DELETE RESTRICT,
                CONSTRAINT fk_anaa_result_categories_leader FOREIGN KEY (category_id, leader_nominee_id)
                    REFERENCES anaa_official_nominees(category_id, id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DROP TABLE IF EXISTS anaa_result_categories");
    }
}