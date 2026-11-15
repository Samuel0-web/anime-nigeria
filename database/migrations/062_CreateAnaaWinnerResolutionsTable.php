<?php
namespace App\Database\Migrations;
use PDO;

class CreateAnaaWinnerResolutionsTable {
    public function up(PDO $pdo): void {
        // The admin_selection fallback for a category still tied after its runoff: one of the still-tied
        // nominees, a mandatory reason, the revision it was decided against, and a separate confirmation.
        // One staff member may record and confirm. UNIQUE per category. A later revision that changes the
        // tie invalidates it, and the service replaces the row, so this table is mutable until winners
        // are published.
        $pdo->exec("CREATE TABLE anaa_winner_resolutions (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                edition_id BIGINT UNSIGNED NOT NULL,
                category_id BIGINT UNSIGNED NOT NULL,
                revision_id BIGINT UNSIGNED NOT NULL,
                method VARCHAR(20) NOT NULL DEFAULT 'admin_selection',
                selected_nominee_id BIGINT UNSIGNED NOT NULL,
                reason VARCHAR(500) NOT NULL,
                recorded_by BIGINT UNSIGNED NULL,
                recorded_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                confirmed_by BIGINT UNSIGNED NULL,
                confirmed_at DATETIME NULL DEFAULT NULL,
                UNIQUE KEY uq_anaa_resolutions_category (edition_id, category_id),
                CONSTRAINT fk_anaa_resolutions_edition FOREIGN KEY (edition_id)
                    REFERENCES anaa_editions(id) ON DELETE RESTRICT,
                CONSTRAINT fk_anaa_resolutions_revision FOREIGN KEY (revision_id)
                    REFERENCES anaa_result_revisions(id) ON DELETE RESTRICT,
                CONSTRAINT fk_anaa_resolutions_nominee FOREIGN KEY (category_id, selected_nominee_id)
                    REFERENCES anaa_official_nominees(category_id, id) ON DELETE RESTRICT,
                CONSTRAINT fk_anaa_resolutions_recorder FOREIGN KEY (recorded_by)
                    REFERENCES users(id) ON DELETE SET NULL,
                CONSTRAINT fk_anaa_resolutions_confirmer FOREIGN KEY (confirmed_by)
                    REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DROP TABLE IF EXISTS anaa_winner_resolutions");
    }
}