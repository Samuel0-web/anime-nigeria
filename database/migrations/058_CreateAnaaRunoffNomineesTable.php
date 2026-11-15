<?php
namespace App\Database\Migrations;
use PDO;

class CreateAnaaRunoffNomineesTable {
    public function up(PDO $pdo): void {
        // The runoff ballot: only the nominees tied for first. original_votes freezes the count they were
        // tied on. Two composite keys keep it honest: the nominee must belong to category_id, and
        // category_id must be the runoff's own category.
        $pdo->exec("CREATE TABLE anaa_runoff_nominees (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                runoff_id BIGINT UNSIGNED NOT NULL,
                category_id BIGINT UNSIGNED NOT NULL,
                official_nominee_id BIGINT UNSIGNED NOT NULL,
                original_votes INT UNSIGNED NOT NULL,
                UNIQUE KEY uq_anaa_runoff_nominee (runoff_id, official_nominee_id),
                KEY idx_anaa_runoff_nominee_category (category_id, official_nominee_id),
                CONSTRAINT fk_anaa_runoff_nominee_runoff FOREIGN KEY (runoff_id, category_id)
                    REFERENCES anaa_runoffs(id, category_id) ON DELETE RESTRICT,
                CONSTRAINT fk_anaa_runoff_nominee_official FOREIGN KEY (category_id, official_nominee_id)
                    REFERENCES anaa_official_nominees(category_id, id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DROP TABLE IF EXISTS anaa_runoff_nominees");
    }
}