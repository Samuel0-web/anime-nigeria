<?php
namespace App\Database\Migrations;
use PDO;

class CreateBugReportAttachmentsTable {
    public function up(PDO $pdo): void {
        // Screenshots live in storage/private/bug-reports/ (NOT under storage/uploads, which is publicly
        // served through public/storage/uploads). storage_name is a server-generated random name; the
        // client's file name is deliberately never stored. Deleting a report cascades these rows, so any
        // code that deletes a report must also delete the files (rows are the only record of the names).
        $pdo->exec("CREATE TABLE bug_report_attachments (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                report_id BIGINT UNSIGNED NOT NULL,
                sort_order TINYINT UNSIGNED NOT NULL,
                storage_name VARCHAR(40) NOT NULL,
                mime_type VARCHAR(20) NOT NULL,
                size_bytes INT UNSIGNED NOT NULL,
                width INT UNSIGNED NOT NULL,
                height INT UNSIGNED NOT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_bug_report_attachments_order (report_id, sort_order),
                UNIQUE KEY uq_bug_report_attachments_file (storage_name),
                CONSTRAINT fk_bug_report_attachments_report FOREIGN KEY (report_id)
                    REFERENCES bug_reports(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DROP TABLE IF EXISTS bug_report_attachments");
    }
}