<?php
namespace App\Database\Migrations;
use PDO;

class CreateAnaaVoteInvalidationsTable {
    public function up(PDO $pdo): void {
        // The ban ledger. One row per edition, member and ban (ban_marker is that account's banned_at
        // value), inserted FIRST inside the invalidation transaction: if the row already exists the event
        // was processed, so a repeat changes nothing and audits nothing. user_id has no foreign key on
        // purpose, so the record survives an account purge like the audit log does. detail holds the
        // per-category counts that were removed.
        $pdo->exec("CREATE TABLE anaa_vote_invalidations (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                edition_id BIGINT UNSIGNED NOT NULL,
                user_id BIGINT UNSIGNED NOT NULL,
                ban_marker DATETIME NOT NULL,
                votes_deleted INT UNSIGNED NOT NULL DEFAULT 0,
                runoff_votes_deleted INT UNSIGNED NOT NULL DEFAULT 0,
                detail TEXT NULL,
                processed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_anaa_invalidations_event (edition_id, user_id, ban_marker),
                CONSTRAINT fk_anaa_invalidations_edition FOREIGN KEY (edition_id)
                    REFERENCES anaa_editions(id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DROP TABLE IF EXISTS anaa_vote_invalidations");
    }
}