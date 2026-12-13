<?php
namespace App\Database\Migrations;
use PDO;

class CreateAnaaRunoffsTable {
    public function up(PDO $pdo): void {
        // At most one runoff per category (UNIQUE): a repeat tie goes to the admin_selection fallback.
        // The window follows the daily 06:00 to 00:00 UTC rule and is derived like any other period.
        // voter_scope is copied from the edition when the runoff is created. trigger_revision_id is the
        // result revision whose tie started it. A runoff is never deleted or silently cancelled: a ban
        // sets needs_review, and only an explicit review_decision (kept or voided, with who, when and why)
        // resolves it. UNIQUE (id, category_id) lets runoff ballots prove they share the runoff's category.
        $pdo->exec("CREATE TABLE anaa_runoffs (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                edition_id BIGINT UNSIGNED NOT NULL,
                category_id BIGINT UNSIGNED NOT NULL,
                first_day DATE NOT NULL,
                last_day DATE NOT NULL,
                opens_at DATETIME NOT NULL,
                closes_at DATETIME NOT NULL,
                closed_early_at DATETIME NULL DEFAULT NULL,
                closed_early_by BIGINT UNSIGNED NULL,
                closed_early_reason VARCHAR(500) NULL,
                voter_scope VARCHAR(30) NOT NULL,
                trigger_revision_id BIGINT UNSIGNED NOT NULL,
                started_by BIGINT UNSIGNED NULL,
                start_reason VARCHAR(500) NOT NULL,
                needs_review TINYINT(1) NOT NULL DEFAULT 0,
                review_note VARCHAR(255) NULL,
                review_decision VARCHAR(10) NULL,
                review_reason VARCHAR(500) NULL,
                reviewed_by BIGINT UNSIGNED NULL,
                reviewed_at DATETIME NULL DEFAULT NULL,
                review_revision_id BIGINT UNSIGNED NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_anaa_runoffs_category (edition_id, category_id),
                UNIQUE KEY uq_anaa_runoffs_id_category (id, category_id),
                KEY idx_anaa_runoffs_closes (closes_at),
                CONSTRAINT fk_anaa_runoffs_edition FOREIGN KEY (edition_id)
                    REFERENCES anaa_editions(id) ON DELETE RESTRICT,
                CONSTRAINT fk_anaa_runoffs_category FOREIGN KEY (category_id)
                    REFERENCES anaa_categories(id) ON DELETE RESTRICT,
                CONSTRAINT fk_anaa_runoffs_revision FOREIGN KEY (trigger_revision_id)
                    REFERENCES anaa_result_revisions(id) ON DELETE RESTRICT,
                CONSTRAINT fk_anaa_runoffs_closer FOREIGN KEY (closed_early_by)
                    REFERENCES users(id) ON DELETE SET NULL,
                CONSTRAINT fk_anaa_runoffs_starter FOREIGN KEY (started_by)
                    REFERENCES users(id) ON DELETE SET NULL,
                CONSTRAINT fk_anaa_runoffs_reviewer FOREIGN KEY (reviewed_by)
                    REFERENCES users(id) ON DELETE SET NULL,
                CONSTRAINT fk_anaa_runoffs_review_revision FOREIGN KEY (review_revision_id)
                    REFERENCES anaa_result_revisions(id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DROP TABLE IF EXISTS anaa_runoffs");
    }
}