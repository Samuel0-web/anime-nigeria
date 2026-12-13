<?php
namespace App\Database\Migrations;
use PDO;

class CreateHelpArticlesTable {
    public function up(PDO $pdo): void {
        // content_html is the sanitised body. content_text is its visible text, only for FULLTEXT search.
        // read_seconds is INTERNAL (estimated reading time): no API ever selects it.
        // first_published_at locks the slug for good once an article has been live.
        $pdo->exec("CREATE TABLE help_articles (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                category_id BIGINT UNSIGNED NOT NULL,
                slug VARCHAR(120) NOT NULL,
                title VARCHAR(160) NOT NULL,
                description VARCHAR(240) NOT NULL DEFAULT '',
                search_tags VARCHAR(300) NOT NULL DEFAULT '',
                content_html MEDIUMTEXT NOT NULL,
                content_text MEDIUMTEXT NOT NULL,
                read_seconds SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                status ENUM('draft','published') NOT NULL DEFAULT 'draft',
                first_published_at DATETIME NULL DEFAULT NULL,
                published_at DATETIME NULL DEFAULT NULL,
                author_id BIGINT UNSIGNED NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_help_articles_slug (slug),
                KEY idx_help_articles_category (category_id, status, title),
                KEY idx_help_articles_updated (updated_at),
                FULLTEXT KEY ft_help_articles_title (title),
                FULLTEXT KEY ft_help_articles_description (description),
                FULLTEXT KEY ft_help_articles_tags (search_tags),
                FULLTEXT KEY ft_help_articles_body (content_text),
                CONSTRAINT fk_help_articles_category FOREIGN KEY (category_id)
                    REFERENCES help_categories(id) ON DELETE RESTRICT,
                CONSTRAINT fk_help_articles_author FOREIGN KEY (author_id)
                    REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DROP TABLE IF EXISTS help_articles");
    }
}