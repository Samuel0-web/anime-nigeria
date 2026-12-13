<?php
namespace App\Database\Migrations;
use PDO;

class CreateAnaaOfficialNomineesTable {
    public function up(PDO $pdo): void {
        // The confirmed ballot, separate from potential nominees and from member nominations. title,
        // parent_title and image are frozen copies, so a later catalogue edit cannot change the ballot.
        // position is the ballot order (alphabetical, so nomination rank does not bias voters). The rank
        // and counts it advanced with are kept. selection_source is 'ranking', or 'exception' for the
        // narrow audited case, with its reason. Never updated by the application; votes will reference
        // this id with a RESTRICT key.
        $pdo->exec("CREATE TABLE anaa_official_nominees (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                edition_id BIGINT UNSIGNED NOT NULL,
                category_id BIGINT UNSIGNED NOT NULL,
                entry_id BIGINT UNSIGNED NOT NULL,
                snapshot_id BIGINT UNSIGNED NOT NULL,
                position SMALLINT UNSIGNED NOT NULL,
                title VARCHAR(200) NOT NULL,
                parent_title VARCHAR(200) NULL,
                image VARCHAR(255) NULL,
                nomination_count INT UNSIGNED NOT NULL,
                distinct_members INT UNSIGNED NOT NULL,
                rank_position SMALLINT UNSIGNED NOT NULL,
                selection_source VARCHAR(20) NOT NULL DEFAULT 'ranking',
                exception_reason VARCHAR(500) NULL,
                confirmed_by BIGINT UNSIGNED NULL,
                confirmed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_anaa_official_candidate (category_id, entry_id),
                UNIQUE KEY uq_anaa_official_category_id (category_id, id),
                KEY idx_anaa_official_ballot (edition_id, category_id, position),
                CONSTRAINT fk_anaa_official_edition FOREIGN KEY (edition_id)
                    REFERENCES anaa_editions(id) ON DELETE RESTRICT,
                CONSTRAINT fk_anaa_official_category FOREIGN KEY (category_id)
                    REFERENCES anaa_categories(id) ON DELETE RESTRICT,
                CONSTRAINT fk_anaa_official_entry FOREIGN KEY (entry_id)
                    REFERENCES anaa_entries(id) ON DELETE RESTRICT,
                CONSTRAINT fk_anaa_official_snapshot FOREIGN KEY (snapshot_id)
                    REFERENCES anaa_nomination_snapshots(id) ON DELETE RESTRICT,
                CONSTRAINT fk_anaa_official_user FOREIGN KEY (confirmed_by)
                    REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DROP TABLE IF EXISTS anaa_official_nominees");
    }
}