<?php
namespace App\Models;

use PDO;

class AncaCategory {
    private const COLUMNS = 'id, edition_id, slug, name, description, prompt, accent, eligibility, is_active, position,
        created_at, updated_at';

    private const EDITABLE = ['slug', 'name', 'description', 'prompt', 'accent', 'eligibility', 'is_active'];

    public function __construct(private PDO $db) {}

    public function forEdition(int $editionId): array {
        $stmt = $this->db->prepare('SELECT ' . self::COLUMNS . ' FROM anca_categories
            WHERE edition_id = :edition_id ORDER BY position ASC, id ASC');
        $stmt->execute([':edition_id' => $editionId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function find(int $id, bool $lock = false): ?array {
        $stmt = $this->db->prepare('SELECT ' . self::COLUMNS . ' FROM anca_categories WHERE id = :id LIMIT 1'
            . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function findBySlug(int $editionId, string $slug): ?array {
        $stmt = $this->db->prepare('SELECT ' . self::COLUMNS . ' FROM anca_categories
            WHERE edition_id = :edition_id AND slug = :slug LIMIT 1');
        $stmt->execute([':edition_id' => $editionId, ':slug' => $slug]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function nextPosition(int $editionId): int {
        $stmt = $this->db->prepare('SELECT COALESCE(MAX(position), 0) + 1 FROM anca_categories WHERE edition_id = :edition_id');
        $stmt->execute([':edition_id' => $editionId]);

        return (int) $stmt->fetchColumn();
    }

    public function create(array $row): int {
        $this->db->prepare('INSERT INTO anca_categories
                (edition_id, slug, name, description, prompt, accent, eligibility, is_active, position)
            VALUES (:edition_id, :slug, :name, :description, :prompt, :accent, :eligibility, :is_active, :position)')
            ->execute([
                ':edition_id' => $row['edition_id'],
                ':slug' => $row['slug'],
                ':name' => $row['name'],
                ':description' => $row['description'],
                ':prompt' => $row['prompt'],
                ':accent' => $row['accent'],
                ':eligibility' => $row['eligibility'],
                ':is_active' => $row['is_active'],
                ':position' => $row['position'],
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
            $this->db->prepare('UPDATE anca_categories SET ' . implode(', ', $sets) . ' WHERE id = :id')->execute($params);
        }
    }

    public function delete(int $id): void {
        $this->db->prepare('DELETE FROM anca_categories WHERE id = :id')->execute([':id' => $id]);
    }

    /** Positions become 1..n in the given order. */
    public function setPositions(int $editionId, array $ids): void {
        $stmt = $this->db->prepare('UPDATE anca_categories SET position = :position
            WHERE id = :id AND edition_id = :edition_id');

        foreach (array_values($ids) as $index => $id) {
            $stmt->execute([':position' => $index + 1, ':id' => $id, ':edition_id' => $editionId]);
        }
    }
}