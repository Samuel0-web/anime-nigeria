<?php
namespace App\Database\Migrations;
use PDO;

class MakeBugReportUsernameNullable {
    public function up(PDO $pdo): void {
        // NULL means "anonymized": set when the reporter's account is deleted.
        $pdo->exec("ALTER TABLE bug_reports MODIFY reporter_username VARCHAR(20) NULL");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("UPDATE bug_reports SET reporter_username = '[deleted]' WHERE reporter_username IS NULL");
        $pdo->exec("ALTER TABLE bug_reports MODIFY reporter_username VARCHAR(20) NOT NULL");
    }
}