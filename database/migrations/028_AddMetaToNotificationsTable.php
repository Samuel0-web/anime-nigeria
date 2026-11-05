<?php
namespace App\Database\Migrations;
use PDO;

class AddMetaToNotificationsTable {
    public function up(PDO $pdo): void {
        // One optional reference, interpreted by the notification's type. Today only 'achievement'
        // notifications use it, and it holds the achievement's slug (never a copy of its name or artwork),
        // so the unlock banner always reads the current definition. NULL for every other notification and
        // for every row created before this migration, which therefore behave exactly as before.
        // No index and no foreign key on purpose: it is read with the row, never searched on its own, and a
        // slug that no longer exists must not block anything.
        $pdo->exec("ALTER TABLE notifications ADD COLUMN meta VARCHAR(64) NULL DEFAULT NULL AFTER cta_label");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("ALTER TABLE notifications DROP COLUMN meta");
    }
}