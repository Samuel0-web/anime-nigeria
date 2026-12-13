<?php
namespace App\Database\Migrations;
use PDO;

class CreateAnaaOutboxTable {
    public function up(PDO $pdo): void {
        // One row per recipient and channel of a dispatch (email or in_app). UNIQUE (dispatch_id, user_id,
        // channel): a member gets a given message once per channel, whatever retries or reruns happen. status is
        // pending, sent, skipped (opted out, no verified email, banned since) or failed (retried until attempts
        // run out). The user key is ON DELETE CASCADE on purpose: purging a deleted account must never be blocked
        // by its outbox rows.
        $pdo->exec("CREATE TABLE anaa_outbox (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                dispatch_id BIGINT UNSIGNED NOT NULL,
                user_id BIGINT UNSIGNED NOT NULL,
                channel VARCHAR(10) NOT NULL,
                status VARCHAR(10) NOT NULL DEFAULT 'pending',
                reason VARCHAR(40) NULL,
                attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
                next_attempt_at DATETIME NOT NULL,
                sent_at DATETIME NULL DEFAULT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_anaa_outbox_recipient (dispatch_id, user_id, channel),
                KEY idx_anaa_outbox_due (status, next_attempt_at, id),
                KEY idx_anaa_outbox_dispatch (dispatch_id, status),
                CONSTRAINT fk_anaa_outbox_dispatch FOREIGN KEY (dispatch_id)
                    REFERENCES anaa_dispatches(id) ON DELETE RESTRICT,
                CONSTRAINT fk_anaa_outbox_user FOREIGN KEY (user_id)
                    REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DROP TABLE IF EXISTS anaa_outbox");
    }
}