<?php
namespace App\Database\Migrations;
use PDO;

class CreateAnaaNominationsTable {
    public function up(PDO $pdo): void {
        // One row per member, category and UTC day. nomination_day is the UTC date of the submission,
        // written by the application from DailyWindow, never from a member's timezone. The UNIQUE key
        // is the real guard against double submissions: a concurrent duplicate fails here, and the
        // category stays locked for that member until the next UTC day. Each day is its own record and
        // counts cumulatively. user_id is SET NULL so counts survive an account removal (NULLs never
        // collide in the unique index). The RESTRICT key on potential_nominee_id protects a candidate
        // that has nominations from deletion.
        $pdo->exec("CREATE TABLE anaa_nominations (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                edition_id BIGINT UNSIGNED NOT NULL,
                category_id BIGINT UNSIGNED NOT NULL,
                potential_nominee_id BIGINT UNSIGNED NOT NULL,
                user_id BIGINT UNSIGNED NULL,
                nomination_day DATE NOT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_anaa_nominations_daily (edition_id, category_id, user_id, nomination_day),
                KEY idx_anaa_nominations_candidate (potential_nominee_id),
                KEY idx_anaa_nominations_category (category_id, potential_nominee_id),
                KEY idx_anaa_nominations_user_day (user_id, nomination_day),
                CONSTRAINT fk_anaa_nominations_edition FOREIGN KEY (edition_id)
                    REFERENCES anaa_editions(id) ON DELETE RESTRICT,
                CONSTRAINT fk_anaa_nominations_category FOREIGN KEY (category_id)
                    REFERENCES anaa_categories(id) ON DELETE RESTRICT,
                CONSTRAINT fk_anaa_nominations_candidate FOREIGN KEY (potential_nominee_id)
                    REFERENCES anaa_potential_nominees(id) ON DELETE RESTRICT,
                CONSTRAINT fk_anaa_nominations_user FOREIGN KEY (user_id)
                    REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DROP TABLE IF EXISTS anaa_nominations");
    }
}