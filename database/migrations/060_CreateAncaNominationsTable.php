<?php
namespace App\Database\Migrations;
use PDO;
use PDOException;

class CreateAncaNominationsTable {
    public function up(PDO $pdo): void {
        // One permanent nomination per member per category. User keys are SET NULL so an account purge is never
        // blocked: the row still counts, and a purged nominee drops out of the ranking.
        $pdo->exec("CREATE TABLE IF NOT EXISTS anca_nominations (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                edition_id BIGINT UNSIGNED NOT NULL,
                category_id BIGINT UNSIGNED NOT NULL,
                nominator_id BIGINT UNSIGNED NULL,
                nominee_id BIGINT UNSIGNED NULL,
                reason VARCHAR(160) NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_anca_nominations_once (category_id, nominator_id),
                KEY idx_anca_nominations_rank (category_id, nominee_id),
                KEY idx_anca_nominations_edition (edition_id, nominator_id),
                CONSTRAINT fk_anca_nominations_edition FOREIGN KEY (edition_id)
                    REFERENCES anca_editions(id) ON DELETE RESTRICT,
                CONSTRAINT fk_anca_nominations_category FOREIGN KEY (category_id)
                    REFERENCES anca_categories(id) ON DELETE RESTRICT,
                CONSTRAINT fk_anca_nominations_nominator FOREIGN KEY (nominator_id)
                    REFERENCES users(id) ON DELETE SET NULL,
                CONSTRAINT fk_anca_nominations_nominee FOREIGN KEY (nominee_id)
                    REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");

        // Some servers refuse a CHECK on SET NULL foreign key columns. The service enforces this rule either way.
        try {
            $pdo->exec('ALTER TABLE anca_nominations
                ADD CONSTRAINT chk_anca_nominations_self CHECK (nominator_id <> nominee_id)');
        } catch (PDOException $e) {
            echo "  Note: self-nomination CHECK not added: {$e->getMessage()}\n";
        }
    }

    public function down(PDO $pdo): void {
        $pdo->exec('DROP TABLE IF EXISTS anca_nominations');
    }
}