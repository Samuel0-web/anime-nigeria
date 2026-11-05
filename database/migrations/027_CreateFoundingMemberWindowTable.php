<?php
namespace App\Database\Migrations;
use PDO;

class CreateFoundingMemberWindowTable {
    public function up(PDO $pdo): void {
        // ONE row, ever (id is pinned to 1). It holds the Founding Member window: the anchor account's
        // created_at and the cutoff derived from it. This migration only creates the table; the row is
        // written once, from real account data, by FoundingWindowService::initialize().
        // *_ts are Unix seconds (the source of truth, immune to time zones); the DATETIME columns are the
        // same instants in UTC for humans. The CHECK keeps cutoff_ts and window_days consistent.
        // anchor_user_id is SET NULL (not CASCADE) so deleting the anchor user can never erase the cutoff.
        // Deliberately NOT linked to the achievement tables: resetting achievements cannot touch it.
        $pdo->exec("CREATE TABLE founding_member_window (
                id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
                anchor_user_id BIGINT UNSIGNED NULL,
                window_days SMALLINT UNSIGNED NOT NULL,
                anchor_ts BIGINT UNSIGNED NOT NULL,
                cutoff_ts BIGINT UNSIGNED NOT NULL,
                anchor_created_at DATETIME NOT NULL,
                cutoff_at DATETIME NOT NULL,
                initialised_at DATETIME NOT NULL,
                CONSTRAINT chk_founding_window_single CHECK (id = 1),
                CONSTRAINT chk_founding_window_span CHECK (window_days > 0 AND cutoff_ts = anchor_ts + window_days * 86400),
                CONSTRAINT fk_founding_window_anchor FOREIGN KEY (anchor_user_id)
                    REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DROP TABLE IF EXISTS founding_member_window");
    }
}