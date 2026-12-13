<?php
namespace App\Database\Migrations;
use PDO;

class CreateAnaaDispatchesTable {
    public function up(PDO $pdo): void {
        // The communications ledger: one row per message the awards system decided to send (a period opened,
        // a closing reminder, a periodic reminder, winners published, an admin heads-up). UNIQUE (edition_id,
        // dispatch_key) is the idempotency guard: a retried or concurrent planner claims a key once, so the same
        // message can never be queued twice. A skipped message is recorded too (status skipped, with a reason),
        // so the history is complete and a skipped slot is never reconsidered. payload is JSON (for example the
        // runoff ids a message covers). Times are UTC DATETIMEs written by the application.
        $pdo->exec("CREATE TABLE anaa_dispatches (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                edition_id BIGINT UNSIGNED NOT NULL,
                kind VARCHAR(30) NOT NULL,
                dispatch_key VARCHAR(80) NOT NULL,
                audience VARCHAR(10) NOT NULL,
                status VARCHAR(10) NOT NULL,
                reason VARCHAR(40) NULL,
                payload TEXT NULL,
                due_at DATETIME NOT NULL,
                recipients INT UNSIGNED NOT NULL DEFAULT 0,
                completed_at DATETIME NULL DEFAULT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_anaa_dispatches_key (edition_id, dispatch_key),
                KEY idx_anaa_dispatches_edition (edition_id, due_at),
                CONSTRAINT fk_anaa_dispatches_edition FOREIGN KEY (edition_id)
                    REFERENCES anaa_editions(id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DROP TABLE IF EXISTS anaa_dispatches");
    }
}