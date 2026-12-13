<?php
namespace App\Database\Migrations;
use PDO;

class CreateAnaaCategoriesTable {
    public function up(PDO $pdo): void {
        // Categories belong to one edition. slug / name / blurb / description / entry_type /
        // filter / featured / accent / image mirror the frontend contract. filter_json holds the
        // admin-facing catalogue filter (for example {"gender":"male"}); it only narrows what the
        // admin sees when picking, it never decides what is on a shortlist. NULL limits mean "use
        // the edition default". is_active is an ordinary flag (no unique index on it).
        $pdo->exec("CREATE TABLE anaa_categories (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                edition_id BIGINT UNSIGNED NOT NULL,
                slug VARCHAR(60) NOT NULL,
                name VARCHAR(80) NOT NULL,
                blurb VARCHAR(200) NOT NULL DEFAULT '',
                description VARCHAR(255) NOT NULL DEFAULT '',
                entry_type ENUM('anime', 'character', 'openingEnding', 'fight') NOT NULL,
                filter_json TEXT NULL,
                accent VARCHAR(20) NOT NULL DEFAULT 'gold',
                image VARCHAR(255) NULL,
                featured TINYINT(1) NOT NULL DEFAULT 0,
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                position SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                shortlist_limit SMALLINT UNSIGNED NULL,
                official_limit SMALLINT UNSIGNED NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_anaa_categories_slug (edition_id, slug),
                KEY idx_anaa_categories_order (edition_id, position),
                CONSTRAINT fk_anaa_categories_edition FOREIGN KEY (edition_id)
                    REFERENCES anaa_editions(id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DROP TABLE IF EXISTS anaa_categories");
    }
}