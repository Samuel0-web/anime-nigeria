<?php
namespace App\Database\Migrations;
use PDO;

class CreateAnaaEntryEligibilityTable {
    public function up(PDO $pdo): void {
        // Which catalogue entries are eligible in which edition. is_new is edition-relative (the
        // frontend's isNew flag): a series is "new" in the year its first season qualifies.
        $pdo->exec("CREATE TABLE anaa_entry_eligibility (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                edition_id BIGINT UNSIGNED NOT NULL,
                entry_id BIGINT UNSIGNED NOT NULL,
                is_eligible TINYINT(1) NOT NULL DEFAULT 1,
                is_new TINYINT(1) NOT NULL DEFAULT 0,
                note VARCHAR(255) NULL,
                created_by BIGINT UNSIGNED NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_anaa_eligibility_pair (edition_id, entry_id),
                KEY idx_anaa_eligibility_entry (entry_id),
                CONSTRAINT fk_anaa_eligibility_edition FOREIGN KEY (edition_id)
                    REFERENCES anaa_editions(id) ON DELETE RESTRICT,
                CONSTRAINT fk_anaa_eligibility_entry FOREIGN KEY (entry_id)
                    REFERENCES anaa_entries(id) ON DELETE RESTRICT,
                CONSTRAINT fk_anaa_eligibility_creator FOREIGN KEY (created_by)
                    REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DROP TABLE IF EXISTS anaa_entry_eligibility");
    }
}