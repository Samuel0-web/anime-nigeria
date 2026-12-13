<?php
namespace App\Database\Migrations;
use PDO;

class CreateAnaaPhaseWindowsTable {
    public function up(PDO $pdo): void {
        // One row per participation period. first_day / last_day are what the admin enters (UTC
        // dates); opens_at / closes_at are derived by DailyWindow::periodFromDays() and stored:
        // opens_at = first_day 06:00 UTC, closes_at = last_day + 1 at 00:00 UTC (exclusive).
        // closed_early_at can only bring the close forward. review_confirmed_* records the
        // manual review that must happen before the next phase (official nominees confirmed for
        // nominations, results confirmed for voting).
        $pdo->exec("CREATE TABLE anaa_phase_windows (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                edition_id BIGINT UNSIGNED NOT NULL,
                phase ENUM('nominations', 'voting') NOT NULL,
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
                UNIQUE KEY uq_anaa_windows_edition_phase (edition_id, phase),
                KEY idx_anaa_windows_opens (opens_at),
                KEY idx_anaa_windows_closes (closes_at),
                CONSTRAINT fk_anaa_windows_edition FOREIGN KEY (edition_id)
                    REFERENCES anaa_editions(id) ON DELETE RESTRICT,
                CONSTRAINT fk_anaa_windows_closer FOREIGN KEY (closed_early_by)
                    REFERENCES users(id) ON DELETE SET NULL,
                CONSTRAINT fk_anaa_windows_reviewer FOREIGN KEY (review_confirmed_by)
                    REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DROP TABLE IF EXISTS anaa_phase_windows");
    }
}