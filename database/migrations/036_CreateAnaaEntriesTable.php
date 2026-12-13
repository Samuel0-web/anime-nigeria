<?php
namespace App\Database\Migrations;
use PDO;

class CreateAnaaEntriesTable {
    public function up(PDO $pdo): void {
        // The catalogue: one row per anime, character, opening/ending or fight, independent of any
        // edition. Eligibility is per edition (anaa_entry_eligibility), never a property of the entry.
        //
        // parent_entry_id links a character / opening-ending / fight to its anime (replacing the
        // frontend's animeTitle string). parent_scope is parent_entry_id, or 0 for anime, so the
        // identity index can reject duplicates for top-level entries too (a UNIQUE index treats
        // NULLs as distinct). The service keeps parent_scope and parent_entry_id in sync and
        // computes title_key (lowercased, whitespace collapsed, cut to 190 characters).
        // attributes is JSON (studio, format, genres, gender, role, kind, artist...).
        // Entries are archived, never deleted: archived_at hides them from pickers only.
        $pdo->exec("CREATE TABLE anaa_entries (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                entry_type ENUM('anime', 'character', 'openingEnding', 'fight') NOT NULL,
                parent_entry_id BIGINT UNSIGNED NULL,
                parent_scope BIGINT UNSIGNED NOT NULL DEFAULT 0,
                title VARCHAR(200) NOT NULL,
                title_key VARCHAR(190) NOT NULL,
                release_date DATE NULL DEFAULT NULL,
                image VARCHAR(255) NULL,
                description TEXT NULL,
                attributes TEXT NULL,
                archived_at DATETIME NULL DEFAULT NULL,
                created_by BIGINT UNSIGNED NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_anaa_entries_identity (entry_type, parent_scope, title_key),
                KEY idx_anaa_entries_search (entry_type, title),
                KEY idx_anaa_entries_parent (parent_entry_id),
                CONSTRAINT fk_anaa_entries_parent FOREIGN KEY (parent_entry_id)
                    REFERENCES anaa_entries(id) ON DELETE RESTRICT,
                CONSTRAINT fk_anaa_entries_creator FOREIGN KEY (created_by)
                    REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DROP TABLE IF EXISTS anaa_entries");
    }
}