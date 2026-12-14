<?php
namespace App\Database\Migrations;
use PDO;

class CreateAncaEditionsTable {
    public function up(PDO $pdo): void {
        // is_active: 1 for the single active edition, NULL for every other one. NEVER 0 (see the ANAA editions migration).
        // phase stores the review phases too: nomination_review and results_review are entered by an explicit staff
        // action, never by the clock. "Not open" is simply the absence of an active edition.
        $pdo->exec("CREATE TABLE IF NOT EXISTS anca_editions (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                award_year SMALLINT UNSIGNED NOT NULL,
                is_active TINYINT UNSIGNED NULL DEFAULT NULL,
                phase ENUM('coming_soon', 'nominations', 'nomination_review', 'voting', 'results_review', 'winners', 'archived')
                    NOT NULL DEFAULT 'coming_soon',
                description TEXT NULL,
                winners_announce_on DATE NULL DEFAULT NULL,
                winners_published_at DATETIME NULL DEFAULT NULL,
                archived_at DATETIME NULL DEFAULT NULL,
                created_by BIGINT UNSIGNED NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_anca_editions_year (award_year),
                UNIQUE KEY uq_anca_editions_active (is_active),
                KEY idx_anca_editions_phase (phase),
                CONSTRAINT fk_anca_editions_creator FOREIGN KEY (created_by)
                    REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");

        // One row per participation period. Same column names as the ANAA windows, so the same helpers read both.
        // opens_at = first_day 06:00 UTC, closes_at = the day after last_day at 00:00 UTC (exclusive).
        $pdo->exec("CREATE TABLE IF NOT EXISTS anca_periods (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                edition_id BIGINT UNSIGNED NOT NULL,
                kind ENUM('nominations', 'voting') NOT NULL,
                first_day DATE NOT NULL,
                last_day DATE NOT NULL,
                opens_at DATETIME NOT NULL,
                closes_at DATETIME NOT NULL,
                closed_early_at DATETIME NULL DEFAULT NULL,
                closed_early_by BIGINT UNSIGNED NULL,
                closed_early_reason VARCHAR(500) NULL,
                review_confirmed_at DATETIME NULL DEFAULT NULL,
                review_confirmed_by BIGINT UNSIGNED NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_anca_periods_edition_kind (edition_id, kind),
                KEY idx_anca_periods_closes (closes_at),
                CONSTRAINT chk_anca_periods_days CHECK (last_day >= first_day),
                CONSTRAINT chk_anca_periods_span CHECK (closes_at > opens_at),
                CONSTRAINT fk_anca_periods_edition FOREIGN KEY (edition_id)
                    REFERENCES anca_editions(id) ON DELETE RESTRICT,
                CONSTRAINT fk_anca_periods_closer FOREIGN KEY (closed_early_by)
                    REFERENCES users(id) ON DELETE SET NULL,
                CONSTRAINT fk_anca_periods_reviewer FOREIGN KEY (review_confirmed_by)
                    REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");

        // eligibility decides who can be NOMINATED, never who can nominate. It is locked once nominations open
        // (enforced by AncaCategoryService under the edition lock).
        $pdo->exec("CREATE TABLE IF NOT EXISTS anca_categories (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                edition_id BIGINT UNSIGNED NOT NULL,
                slug VARCHAR(60) NOT NULL,
                name VARCHAR(80) NOT NULL,
                description VARCHAR(300) NOT NULL DEFAULT '',
                prompt VARCHAR(160) NULL,
                accent VARCHAR(20) NOT NULL DEFAULT 'gold',
                eligibility ENUM('all_members', 'staff') NOT NULL DEFAULT 'all_members',
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                position SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_anca_categories_slug (edition_id, slug),
                KEY idx_anca_categories_order (edition_id, position),
                CONSTRAINT fk_anca_categories_edition FOREIGN KEY (edition_id)
                    REFERENCES anca_editions(id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
    }

    public function down(PDO $pdo): void {
        $pdo->exec('DROP TABLE IF EXISTS anca_categories');
        $pdo->exec('DROP TABLE IF EXISTS anca_periods');
        $pdo->exec('DROP TABLE IF EXISTS anca_editions');
    }
}