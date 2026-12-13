<?php
namespace App\Database\Migrations;
use PDO;

class CreateAnaaPhaseTransitionsTable {
    public function up(PDO $pdo): void {
        // Append-only history. UNIQUE (edition_id, to_phase): an edition enters each phase at most
        // once, so a retried or double-submitted transition fails here instead of repeating.
        // checklist is the JSON list of checks that passed. actor_label is a snapshot.
        $pdo->exec("CREATE TABLE anaa_phase_transitions (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                edition_id BIGINT UNSIGNED NOT NULL,
                from_phase ENUM('coming_soon', 'nominations', 'voting', 'winners', 'archived') NOT NULL,
                to_phase ENUM('coming_soon', 'nominations', 'voting', 'winners', 'archived') NOT NULL,
                actor_user_id BIGINT UNSIGNED NULL,
                actor_label VARCHAR(150) NULL,
                checklist TEXT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_anaa_transitions_target (edition_id, to_phase),
                KEY idx_anaa_transitions_edition (edition_id, created_at),
                CONSTRAINT fk_anaa_transitions_edition FOREIGN KEY (edition_id)
                    REFERENCES anaa_editions(id) ON DELETE RESTRICT,
                CONSTRAINT fk_anaa_transitions_actor FOREIGN KEY (actor_user_id)
                    REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DROP TABLE IF EXISTS anaa_phase_transitions");
    }
}