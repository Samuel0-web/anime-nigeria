<?php
namespace App\Database\Migrations;
use PDO;

class AddCategoryKeyToAnaaOfficialNomineesTable {
    public function up(PDO $pdo): void {
        // Lets votes, runoff ballots, results and winners reference (category_id, id), so the database
        // itself guarantees a nominee is only ever used in its own category.
        $pdo->exec("ALTER TABLE anaa_official_nominees ADD UNIQUE KEY uq_anaa_official_category_id (category_id, id)");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("ALTER TABLE anaa_official_nominees DROP INDEX uq_anaa_official_category_id");
    }
}