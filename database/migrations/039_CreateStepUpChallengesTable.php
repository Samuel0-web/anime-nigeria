<?php
namespace App\Database\Migrations;
use PDO;

class CreateStepUpChallengesTable {
    public function up(PDO $pdo): void {
        // One row is one verification: first a pending challenge (email code) or nothing (password),
        // then a verified grant, then consumed. Plaintext codes and grant tokens are never stored:
        // code_hash is an HMAC (APP_KEY), token_hash a SHA-256 of a 256-bit random token.
        // login_session_id binds the grant to one login session (no FK: it is only a binding).
        $pdo->exec("CREATE TABLE step_up_challenges (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                user_id BIGINT UNSIGNED NOT NULL,
                login_session_id BIGINT UNSIGNED NOT NULL,
                scope VARCHAR(48) NOT NULL,
                method ENUM('password', 'email_code') NOT NULL,
                nonce CHAR(32) NULL,
                code_hash CHAR(64) NULL,
                attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
                claims TINYINT UNSIGNED NOT NULL DEFAULT 0,
                expires_at TIMESTAMP NULL DEFAULT NULL,
                last_sent_at TIMESTAMP NULL DEFAULT NULL,
                verified_at TIMESTAMP NULL DEFAULT NULL,
                token_hash CHAR(64) NULL,
                grant_expires_at TIMESTAMP NULL DEFAULT NULL,
                consumed_at TIMESTAMP NULL DEFAULT NULL,
                invalidated_at TIMESTAMP NULL DEFAULT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_step_up_token (token_hash),
                KEY idx_step_up_lookup (user_id, login_session_id, scope),
                KEY idx_step_up_created (created_at),
                CONSTRAINT fk_step_up_user FOREIGN KEY (user_id)
                    REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DROP TABLE IF EXISTS step_up_challenges");
    }
}