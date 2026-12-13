<?php
namespace App\Database\Migrations;
use PDO;

class CreateHelpCategoriesTable {
    public function up(PDO $pdo): void {
        // Hidden by default. The icon is validated against an allowlist in HelpAdminService.
        $pdo->exec("CREATE TABLE help_categories (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                slug VARCHAR(60) NOT NULL,
                name VARCHAR(40) NOT NULL,
                description VARCHAR(240) NOT NULL DEFAULT '',
                icon VARCHAR(40) NOT NULL DEFAULT 'fa-circle-question',
                sort_order INT UNSIGNED NOT NULL DEFAULT 0,
                is_published BOOLEAN NOT NULL DEFAULT FALSE,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_help_categories_slug (slug),
                UNIQUE KEY uq_help_categories_name (name),
                KEY idx_help_categories_order (is_published, sort_order)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DROP TABLE IF EXISTS help_categories");
    }
}