<?php
namespace App\Database\Migrations;
use PDO;

class CreateBugReportsTable {
    public function up(PDO $pdo): void {
        // One row per member report. reporter_username is a snapshot so history survives a rename;
        // user_id is SET NULL (not CASCADE) so deleting an account never erases the report.
        // Everything in the ip/device/UA group is OBSERVED BY THE SERVER; the viewport/screen/language
        // group is the only client-supplied diagnostics, validated and range-checked before it is stored.
        // The CHECK keeps a close reason from existing on a report that is not Closed.
        $pdo->exec("CREATE TABLE bug_reports (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                user_id BIGINT UNSIGNED NULL,
                reporter_username VARCHAR(20) NOT NULL,
                reported_page VARCHAR(500) NULL,
                description TEXT NOT NULL,
                status ENUM('new', 'investigating', 'resolved', 'closed') NOT NULL DEFAULT 'new',
                close_reason ENUM('wont_fix', 'duplicate', 'cannot_reproduce') NULL DEFAULT NULL,
                investigating_at TIMESTAMP NULL DEFAULT NULL,
                resolved_at TIMESTAMP NULL DEFAULT NULL,
                closed_at TIMESTAMP NULL DEFAULT NULL,
                ip_address VARCHAR(45) NULL,
                user_agent VARCHAR(500) NULL,
                device_type VARCHAR(50) NULL,
                brand VARCHAR(100) NULL,
                model VARCHAR(100) NULL,
                os VARCHAR(100) NULL,
                os_version VARCHAR(100) NULL,
                browser VARCHAR(100) NULL,
                browser_version VARCHAR(100) NULL,
                is_bot BOOLEAN NOT NULL DEFAULT FALSE,
                viewport_width SMALLINT UNSIGNED NULL,
                viewport_height SMALLINT UNSIGNED NULL,
                screen_width SMALLINT UNSIGNED NULL,
                screen_height SMALLINT UNSIGNED NULL,
                pixel_ratio DECIMAL(4,2) NULL,
                language VARCHAR(35) NULL,
                timezone VARCHAR(64) NULL,
                touch_points TINYINT UNSIGNED NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_bug_reports_status_feed (status, id),
                INDEX idx_bug_reports_user (user_id),
                CONSTRAINT chk_bug_reports_close_reason CHECK (close_reason IS NULL OR status = 'closed'),
                CONSTRAINT fk_bug_reports_user FOREIGN KEY (user_id)
                    REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DROP TABLE IF EXISTS bug_reports");
    }
}