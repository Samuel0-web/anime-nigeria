<?php
namespace App\Models;
use PDO;

class HelpCategory {
    public function __construct(private PDO $db) {}

    /** Admin: everything, in display order, with article counts. */
    public function all(): array {
        return $this->db->query("SELECT c.id, c.slug, c.name, c.description, c.icon, c.sort_order, c.is_published,
                (SELECT COUNT(*) FROM help_articles a WHERE a.category_id = c.id) AS total_count,
                (SELECT COUNT(*) FROM help_articles a WHERE a.category_id = c.id AND a.status = 'published') AS published_count
            FROM help_categories c ORDER BY c.sort_order ASC, c.id ASC")->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Members: published categories that have at least one published article. */
    public function publicAll(): array {
        return $this->db->query("SELECT c.slug, c.name, c.description, c.icon, COUNT(a.id) AS article_count
            FROM help_categories c
            INNER JOIN help_articles a ON a.category_id = c.id AND a.status = 'published'
            WHERE c.is_published = 1 GROUP BY c.id ORDER BY c.sort_order ASC, c.id ASC")->fetchAll(PDO::FETCH_ASSOC);
    }

    public function publicBySlug(string $slug): array|false {
        $stmt = $this->db->prepare("SELECT id, slug, name, description FROM help_categories
            WHERE slug = :slug AND is_published = 1 LIMIT 1");
        $stmt->execute([':slug' => $slug]);

        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function findById(int $id): array|false {
        $stmt = $this->db->prepare("SELECT * FROM help_categories WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $id]);

        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function findByName(string $name): array|false {
        $stmt = $this->db->prepare("SELECT * FROM help_categories WHERE name = :name LIMIT 1");
        $stmt->execute([':name' => $name]);

        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function slugExists(string $slug): bool {
        $stmt = $this->db->prepare("SELECT 1 FROM help_categories WHERE slug = :slug LIMIT 1");
        $stmt->execute([':slug' => $slug]);

        return $stmt->fetchColumn() !== false;
    }

    public function nextSortOrder(): int {
        return (int) $this->db->query("SELECT COALESCE(MAX(sort_order), 0) + 1 FROM help_categories")->fetchColumn();
    }

    public function create(string $slug, string $name, string $description, string $icon, bool $published, int $sort): int {
        $stmt = $this->db->prepare("INSERT INTO help_categories (slug, name, description, icon, is_published, sort_order)
            VALUES (:slug, :name, :description, :icon, :published, :sort)");
        $stmt->execute([':slug' => $slug, ':name' => $name, ':description' => $description, ':icon' => $icon,
            ':published' => (int) $published, ':sort' => $sort]);

        return (int) $this->db->lastInsertId();
    }

    /** The slug is permanent. */
    public function update(int $id, string $name, string $description, string $icon, bool $published): void {
        $stmt = $this->db->prepare("UPDATE help_categories SET name = :name, description = :description,
            icon = :icon, is_published = :published WHERE id = :id");
        $stmt->execute([':id' => $id, ':name' => $name, ':description' => $description, ':icon' => $icon,
            ':published' => (int) $published]);
    }

    /** @return int[] every category id, row-locked, in current order */
    public function lockAllIds(): array {
        return array_map('intval', $this->db->query("SELECT id FROM help_categories
            ORDER BY sort_order ASC, id ASC FOR UPDATE")->fetchAll(PDO::FETCH_COLUMN));
    }

    public function setSortOrder(int $id, int $position): void {
        $this->db->prepare("UPDATE help_categories SET sort_order = :p WHERE id = :id")
            ->execute([':p' => $position, ':id' => $id]);
    }

    /** @param int[] $ids @return int[] ids that exist (row-locked) */
    public function lockByIds(array $ids): array {
        $stmt = $this->db->prepare("SELECT id FROM help_categories
            WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ") FOR UPDATE");
        $stmt->execute(array_values($ids));

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @param int[] $ids */
    public function articleCount(array $ids): int {
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM help_articles
            WHERE category_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")");
        $stmt->execute(array_values($ids));

        return (int) $stmt->fetchColumn();
    }

    /** @param int[] $ids */
    public function deleteMany(array $ids): int {
        $stmt = $this->db->prepare("DELETE FROM help_categories
            WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")");
        $stmt->execute(array_values($ids));

        return $stmt->rowCount();
    }
}