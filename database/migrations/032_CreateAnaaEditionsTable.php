<?php
namespace App\Database\Migrations;
use PDO;

class CreateAnaaEditionsTable {
    public function up(PDO $pdo): void {
        // is_active: 1 for the single active edition, NULL for every other edition. NEVER 0.
        // A UNIQUE index allows any number of NULLs but only one 0, so writing 0 for an inactive
        // edition would make the second inactive edition fail. Application code must write NULL.
        //
        // The runoff_* columns are VARCHAR so the allowed values can grow without a migration.
        // They must all be set before voting starts; the service locks them once it does.
        // winners_published_at / phase are what the winner-protection triggers (Stage 4) read.
        $pdo->exec("CREATE TABLE anaa_editions (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                award_year SMALLINT UNSIGNED NOT NULL,
                is_active TINYINT UNSIGNED NULL DEFAULT NULL,
                phase ENUM('coming_soon', 'nominations', 'voting', 'winners', 'archived')
                    NOT NULL DEFAULT 'coming_soon',
                description TEXT NULL,
                hero_image VARCHAR(255) NULL,
                hero_image_alt VARCHAR(200) NULL,
                eligibility_start DATE NULL DEFAULT NULL,
                eligibility_end DATE NULL DEFAULT NULL,
                default_shortlist_size SMALLINT UNSIGNED NOT NULL DEFAULT 15,
                default_official_limit SMALLINT UNSIGNED NOT NULL DEFAULT 5,
                reminder_lead_hours SMALLINT UNSIGNED NOT NULL DEFAULT 48,
                periodic_email_days TINYINT UNSIGNED NOT NULL DEFAULT 5,
                runoff_voter_scope VARCHAR(30) NULL,
                runoff_duration_days TINYINT UNSIGNED NULL,
                runoff_fallback_method VARCHAR(30) NULL,
                runoff_configured_at DATETIME NULL DEFAULT NULL,
                shortlist_published_at DATETIME NULL DEFAULT NULL,
                winners_published_at DATETIME NULL DEFAULT NULL,
                archived_at DATETIME NULL DEFAULT NULL,
                created_by BIGINT UNSIGNED NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_anaa_editions_year (award_year),
                UNIQUE KEY uq_anaa_editions_active (is_active),
                KEY idx_anaa_editions_phase (phase),
                CONSTRAINT fk_anaa_editions_creator FOREIGN KEY (created_by)
                    REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DROP TABLE IF EXISTS anaa_editions");
    }
}