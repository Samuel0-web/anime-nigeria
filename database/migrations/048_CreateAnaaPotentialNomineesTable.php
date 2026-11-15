<?php
namespace App\Database\Migrations;
use PDO;

class CreateAnaaPotentialNomineesTable {
    public function up(PDO $pdo): void {
        // The admin-curated shortlist members nominate from. Distinct from member nominations and
        // from official nominees. UNIQUE (category_id, entry_id): an entry appears once per
        // category, but may appear in several categories. Every foreign key is RESTRICT, so a
        // candidate with nominations, or a category or entry in use, cannot be deleted.
        $pdo->exec("CREATE TABLE anaa_potential_nominees (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                edition_id BIGINT UNSIGNED NOT NULL,
                category_id BIGINT UNSIGNED NOT NULL,
                entry_id BIGINT UNSIGNED NOT NULL,
                position SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                added_by BIGINT UNSIGNED NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_anaa_potential_pair (category_id, entry_id),
                KEY idx_anaa_potential_edition (edition_id),
                KEY idx_anaa_potential_entry (entry_id),
                CONSTRAINT fk_anaa_potential_edition FOREIGN KEY (edition_id)
                    REFERENCES anaa_editions(id) ON DELETE RESTRICT,
                CONSTRAINT fk_anaa_potential_category FOREIGN KEY (category_id)
                    REFERENCES anaa_categories(id) ON DELETE RESTRICT,
                CONSTRAINT fk_anaa_potential_entry FOREIGN KEY (entry_id)
                    REFERENCES anaa_entries(id) ON DELETE RESTRICT,
                CONSTRAINT fk_anaa_potential_adder FOREIGN KEY (added_by)
                    REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DROP TABLE IF EXISTS anaa_potential_nominees");
    }
}