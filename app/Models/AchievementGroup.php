<?php
namespace App\Models;
use PDO;

class AchievementGroup {
    private const COLUMNS = 'id, group_key, name, description, artwork_type, artwork_value';

    public function __construct(private PDO $db) {}

    public function all(): array {
        return $this->db->query('SELECT ' . self::COLUMNS . ' FROM achievement_groups ORDER BY id')
            ->fetchAll(PDO::FETCH_ASSOC);
    }

    public function findByKey(string $groupKey): ?array {
        $stmt = $this->db->prepare('SELECT ' . self::COLUMNS . ' FROM achievement_groups
            WHERE group_key = :group_key LIMIT 1');
        $stmt->execute([':group_key' => $groupKey]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** @return string[] */
    public function keys(): array {
        return array_map('strval',
            $this->db->query('SELECT group_key FROM achievement_groups ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
    }

    public function create(array $row): int {
        $stmt = $this->db->prepare('INSERT INTO achievement_groups
                (group_key, name, description, artwork_type, artwork_value)
            VALUES (:group_key, :name, :description, :artwork_type, :artwork_value)');
        $stmt->execute([
            ':group_key'     => $row['group_key'],
            ':name'          => $row['name'],
            ':description'   => $row['description'],
            ':artwork_type'  => $row['artwork_type'],
            ':artwork_value' => $row['artwork_value'],
        ]);

        return (int) $this->db->lastInsertId();
    }

    /** Catalogue-owned fields only. The group_key (identity) is never changed. */
    public function update(int $id, array $row): void {
        $stmt = $this->db->prepare('UPDATE achievement_groups SET name = :name, description = :description,
                artwork_type = :artwork_type, artwork_value = :artwork_value WHERE id = :id');
        $stmt->execute([
            ':id'            => $id,
            ':name'          => $row['name'],
            ':description'   => $row['description'],
            ':artwork_type'  => $row['artwork_type'],
            ':artwork_value' => $row['artwork_value'],
        ]);
    }
}