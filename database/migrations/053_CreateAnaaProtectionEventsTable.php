<?php
namespace App\Database\Migrations;
use PDO;

class CreateAnaaProtectionEventsTable {
    public function up(PDO $pdo): void {
        // Append-only history of the database protection. One row per successful install or skip; the
        // latest row is the current record. reason is what the person deploying wrote when skipping,
        // db_error is the database's own error text. Rows are never updated or deleted (the protection
        // triggers enforce that once they are installed).
        $pdo->exec("CREATE TABLE anaa_protection_events (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                event VARCHAR(30) NOT NULL,
                reason VARCHAR(500) NULL,
                db_error VARCHAR(500) NULL,
                detail VARCHAR(500) NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_anaa_protection_events_event (event, id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DROP TABLE IF EXISTS anaa_protection_events");
    }
}