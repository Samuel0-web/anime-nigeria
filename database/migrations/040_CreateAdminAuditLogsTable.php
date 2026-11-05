<?php
namespace App\Database\Migrations;
use PDO;

class CreateAdminAuditLogsTable {
    public function up(PDO $pdo): void {
        // Append-only by design: the model exposes insert and read only. The actor columns are
        // snapshots, so records stay meaningful if the account is renamed or removed.
        // metadata holds allow-listed, secret-free JSON (see config/audit_actions.php).
        $pdo->exec("CREATE TABLE admin_audit_logs (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                request_id CHAR(16) NOT NULL,
                actor_user_id BIGINT UNSIGNED NULL,
                actor_label VARCHAR(150) NULL,
                actor_role VARCHAR(20) NULL,
                action VARCHAR(64) NOT NULL,
                resource_type VARCHAR(40) NOT NULL,
                resource_id VARCHAR(64) NULL,
                outcome ENUM('success', 'failure', 'denied') NOT NULL,
                metadata TEXT NULL,
                ip_address VARCHAR(45) NULL,
                KEY idx_audit_created (created_at),
                KEY idx_audit_actor (actor_user_id, created_at),
                KEY idx_audit_action (action, created_at),
                KEY idx_audit_resource (resource_type, resource_id),
                KEY idx_audit_outcome (outcome, created_at),
                CONSTRAINT fk_audit_actor FOREIGN KEY (actor_user_id)
                    REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DROP TABLE IF EXISTS admin_audit_logs");
    }
}