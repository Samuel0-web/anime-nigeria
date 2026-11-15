<?php
namespace App\Models;
use PDO;

class AnaaCategory {
    private const COLUMNS = 'id, edition_id, slug, name, blurb, description, entry_type, filter_json, accent,
        image, featured, is_active, position, shortlist_limit, official_limit, created_at, updated_at';

    /** The only columns update() will write. entry_type and edition_id never change. */
    private const EDITABLE = ['slug', 'name', 'blurb', 'description', 'filter_json', 'accent', 'image',
        'featured', 'is_active', 'shortlist_limit', 'official_limit'];

    public function __construct(private PDO $db) {}

    public function forEdition(int $editionId): array {
        $stmt = $this->db->prepare('SELECT ' . self::COLUMNS . ' FROM anaa_categories
            WHERE edition_id = :edition_id ORDER BY position ASC, id ASC');
        $stmt->execute([':edition_id' => $editionId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function find(int $id, bool $lock = false): ?array {
        $stmt = $this->db->prepare('SELECT ' . self::COLUMNS . ' FROM anaa_categories WHERE id = :id LIMIT 1'
            . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function findBySlug(int $editionId, string $slug): ?array {
        $stmt = $this->db->prepare('SELECT ' . self::COLUMNS . ' FROM anaa_categories
            WHERE edition_id = :edition_id AND slug = :slug LIMIT 1');
        $stmt->execute([':edition_id' => $editionId, ':slug' => $slug]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function nextPosition(int $editionId): int {
        $stmt = $this->db->prepare('SELECT COALESCE(MAX(position), 0) + 1 FROM anaa_categories WHERE edition_id = :edition_id');
        $stmt->execute([':edition_id' => $editionId]);

        return (int) $stmt->fetchColumn();
    }

    public function create(array $row): int {
        $stmt = $this->db->prepare('INSERT INTO anaa_categories
                (edition_id, slug, name, blurb, description, entry_type, filter_json, accent, image,
                 featured, is_active, position, shortlist_limit, official_limit)
            VALUES (:edition_id, :slug, :name, :blurb, :description, :entry_type, :filter_json, :accent, :image,
                 :featured, :is_active, :position, :shortlist_limit, :official_limit)');
        $stmt->execute([
            ':edition_id' => $row['edition_id'],
            ':slug' => $row['slug'],
            ':name' => $row['name'],
            ':blurb' => $row['blurb'],
            ':description' => $row['description'],
            ':entry_type' => $row['entry_type'],
            ':filter_json' => $row['filter_json'],
            ':accent' => $row['accent'],
            ':image' => $row['image'],
            ':featured' => $row['featured'],
            ':is_active' => $row['is_active'],
            ':position' => $row['position'],
            ':shortlist_limit' => $row['shortlist_limit'],
            ':official_limit' => $row['official_limit'],
        ]);

        return (int) $this->db->lastInsertId();
    }

    public function update(int $id, array $fields): void {
        $sets = [];
        $params = [':id' => $id];

        foreach ($fields as $column => $value) {
            if (!in_array($column, self::EDITABLE, true)) {
                throw new \InvalidArgumentException("Column '{$column}' cannot be updated here.");
            }

            $sets[] = "{$column} = :{$column}";
            $params[":{$column}"] = $value;
        }

        if ($sets !== []) {
            $this->db->prepare('UPDATE anaa_categories SET ' . implode(', ', $sets) . ' WHERE id = :id')->execute($params);
        }
    }

    public function delete(int $id): void {
        $this->db->prepare('DELETE FROM anaa_categories WHERE id = :id')->execute([':id' => $id]);
    }

    /** Positions become 1..n in the given order. */
    public function setPositions(int $editionId, array $ids): void {
        $stmt = $this->db->prepare('UPDATE anaa_categories SET position = :position
            WHERE id = :id AND edition_id = :edition_id');

        foreach (array_values($ids) as $index => $id) {
            $stmt->execute([':position' => $index + 1, ':id' => $id, ':edition_id' => $editionId]);
        }
    }
}