<?php
namespace App\Database\Migrations;
use PDO;

class CreateAnaaWinnersTable {
    public function up(PDO $pdo): void {
        // One winner per category, ever: UNIQUE (edition_id, category_id) makes joint winners impossible
        // in the database itself. Winners are catalogue entries, so there is no username. The nominee's
        // name and image, the category's name, slug and accent, and the award year are copied here, so
        // later catalogue or category edits cannot rewrite history. No vote counts: those stay private in
        // anaa_results. resolution_method is votes, runoff or admin_selection; revision_id is the
        // confirmed revision the winner came from.
        $pdo->exec("CREATE TABLE anaa_winners (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                edition_id BIGINT UNSIGNED NOT NULL,
                category_id BIGINT UNSIGNED NOT NULL,
                official_nominee_id BIGINT UNSIGNED NOT NULL,
                nominee_title VARCHAR(200) NOT NULL,
                nominee_parent_title VARCHAR(200) NULL,
                nominee_image VARCHAR(255) NULL,
                category_name VARCHAR(80) NOT NULL,
                category_slug VARCHAR(60) NOT NULL,
                category_accent VARCHAR(20) NOT NULL,
                award_year SMALLINT UNSIGNED NOT NULL,
                resolution_method VARCHAR(20) NOT NULL,
                revision_id BIGINT UNSIGNED NOT NULL,
                created_by BIGINT UNSIGNED NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_anaa_winners_category (edition_id, category_id),
                CONSTRAINT fk_anaa_winners_edition FOREIGN KEY (edition_id)
                    REFERENCES anaa_editions(id) ON DELETE RESTRICT,
                CONSTRAINT fk_anaa_winners_nominee FOREIGN KEY (category_id, official_nominee_id)
                    REFERENCES anaa_official_nominees(category_id, id) ON DELETE RESTRICT,
                CONSTRAINT fk_anaa_winners_revision FOREIGN KEY (revision_id)
                    REFERENCES anaa_result_revisions(id) ON DELETE RESTRICT,
                CONSTRAINT fk_anaa_winners_creator FOREIGN KEY (created_by)
                    REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DROP TABLE IF EXISTS anaa_winners");
    }
}