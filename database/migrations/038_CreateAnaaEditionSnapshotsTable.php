<?php
namespace App\Database\Migrations;
use PDO;

class CreateAnaaEditionSnapshotsTable {
    public function up(PDO $pdo): void {
        // Frozen JSON payloads. kind 'public_winners' is what the permanent cache is rebuilt from:
        // names, images, categories and accents only, never vote counts. UNIQUE (edition_id, kind)
        // means one snapshot per kind, and the application never updates or deletes a row. The
        // Stage 4 triggers enforce that in the database as well. checksum is sha256 of payload.
        $pdo->exec("CREATE TABLE anaa_edition_snapshots (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                edition_id BIGINT UNSIGNED NOT NULL,
                kind VARCHAR(40) NOT NULL,
                payload MEDIUMTEXT NOT NULL,
                checksum CHAR(64) NOT NULL,
                created_by BIGINT UNSIGNED NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_anaa_snapshots_kind (edition_id, kind),
                CONSTRAINT fk_anaa_snapshots_edition FOREIGN KEY (edition_id)
                    REFERENCES anaa_editions(id) ON DELETE RESTRICT,
                CONSTRAINT fk_anaa_snapshots_creator FOREIGN KEY (created_by)
                    REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DROP TABLE IF EXISTS anaa_edition_snapshots");
    }
}