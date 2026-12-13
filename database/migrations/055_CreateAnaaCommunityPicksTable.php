<?php
namespace App\Database\Migrations;
use PDO;

class CreateAnaaCommunityPicksTable {
    public function up(PDO $pdo): void {
        // Admin-curated Community Picks of one edition: a catalogue entry, an optional label and an optional
        // accent. The entry's image is what members see; the accent is only the card background for an entry
        // with no image (NULL means the default). Independent of nominations, official nominees, votes and
        // winners. UNIQUE (edition_id,
        // entry_id): an entry is picked once per edition. The 12-pick maximum and "editable until the edition
        // is archived" are enforced by CommunityPickService under the edition row lock, not by a trigger.
        // Both foreign keys are RESTRICT and entries are archived, never deleted, so a pick survives its
        // entry being archived later.
        $pdo->exec("CREATE TABLE anaa_community_picks (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                edition_id BIGINT UNSIGNED NOT NULL,
                entry_id BIGINT UNSIGNED NOT NULL,
                label VARCHAR(40) NULL,
                accent VARCHAR(20) NULL,
                position SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                added_by BIGINT UNSIGNED NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_anaa_picks_entry (edition_id, entry_id),
                KEY idx_anaa_picks_order (edition_id, position),
                KEY idx_anaa_picks_entry (entry_id),
                CONSTRAINT fk_anaa_picks_edition FOREIGN KEY (edition_id)
                    REFERENCES anaa_editions(id) ON DELETE RESTRICT,
                CONSTRAINT fk_anaa_picks_entry FOREIGN KEY (entry_id)
                    REFERENCES anaa_entries(id) ON DELETE RESTRICT,
                CONSTRAINT fk_anaa_picks_adder FOREIGN KEY (added_by)
                    REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DROP TABLE IF EXISTS anaa_community_picks");
    }
}