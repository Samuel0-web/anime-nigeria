<?php
namespace App\Models;
use PDO;

class Achievement {
    private const COLUMNS = 'a.id, a.slug, a.name, a.description, a.story, a.artwork_type,
        a.artwork_value, a.is_hidden, a.group_id, g.group_key';

    public function __construct(private PDO $db) {}

    public function all(): array {
        return $this->db->query('SELECT ' . self::COLUMNS . ' FROM achievements a
            LEFT JOIN achievement_groups g ON g.id = a.group_id ORDER BY a.id')->fetchAll(PDO::FETCH_ASSOC);
    }

    public function findBySlug(string $slug): ?array {
        $stmt = $this->db->prepare('SELECT ' . self::COLUMNS . ' FROM achievements a
            LEFT JOIN achievement_groups g ON g.id = a.group_id WHERE a.slug = :slug LIMIT 1');
        $stmt->execute([':slug' => $slug]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** @return string[] */
    public function slugs(): array {
        return array_map('strval',
            $this->db->query('SELECT slug FROM achievements ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
    }

    public function create(array $row): int {
        $stmt = $this->db->prepare('INSERT INTO achievements
                (slug, name, description, story, artwork_type, artwork_value, is_hidden, group_id)
            VALUES (:slug, :name, :description, :story, :artwork_type, :artwork_value, :is_hidden, :group_id)');
        $stmt->execute([
            ':slug'          => $row['slug'],
            ':name'          => $row['name'],
            ':description'   => $row['description'],
            ':story'         => $row['story'],
            ':artwork_type'  => $row['artwork_type'],
            ':artwork_value' => $row['artwork_value'],
            ':is_hidden'     => (int) $row['is_hidden'],
            ':group_id'      => $row['group_id'],
        ]);

        return (int) $this->db->lastInsertId();
    }

    /** Catalogue-owned fields only. The slug (identity) is never changed. */
    public function update(int $id, array $row): void {
        $stmt = $this->db->prepare('UPDATE achievements SET name = :name, description = :description,
                story = :story, artwork_type = :artwork_type, artwork_value = :artwork_value,
                is_hidden = :is_hidden, group_id = :group_id WHERE id = :id');
        $stmt->execute([
            ':id'            => $id,
            ':name'          => $row['name'],
            ':description'   => $row['description'],
            ':story'         => $row['story'],
            ':artwork_type'  => $row['artwork_type'],
            ':artwork_value' => $row['artwork_value'],
            ':is_hidden'     => (int) $row['is_hidden'],
            ':group_id'      => $row['group_id'],
        ]);
    }
}