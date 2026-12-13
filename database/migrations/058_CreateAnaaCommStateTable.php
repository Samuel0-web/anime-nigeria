<?php
namespace App\Database\Migrations;
use PDO;

class CreateAnaaCommStateTable {
    public function up(PDO $pdo): void {
        // The periodic reminders' own state, one row per edition and stream (nominations or voting).
        // last_message_at is when a start, closing-soon or periodic message of the stream was last dispatched
        // (a periodic reminder is skipped within 24 hours of it). last_periodic_slot is the highest periodic
        // slot already handled, dispatched or skipped, so a slot is never reconsidered.
        $pdo->exec("CREATE TABLE anaa_comm_state (
                edition_id BIGINT UNSIGNED NOT NULL,
                stream VARCHAR(20) NOT NULL,
                last_message_at DATETIME NULL DEFAULT NULL,
                last_periodic_slot SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (edition_id, stream),
                CONSTRAINT fk_anaa_comm_state_edition FOREIGN KEY (edition_id)
                    REFERENCES anaa_editions(id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DROP TABLE IF EXISTS anaa_comm_state");
    }
}