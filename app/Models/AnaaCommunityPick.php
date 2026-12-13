<?php
namespace App\Models;
use PDO;

class AnaaCommunityPick {
    private const EDITABLE = ['label', 'accent'];

    /** A pick joined with its catalogue entry and the entry's parent title. */
    private const SELECT = 'cp.id, cp.edition_id, cp.entry_id, cp.label, cp.accent, cp.position,
        e.entry_type, e.title, e.image, e.attributes, e.archived_at, p.title AS parent_title';

    private const FROM = 'FROM anaa_community_picks cp
        INNER JOIN anaa_entries e ON e.id = cp.entry_id
        LEFT JOIN anaa_entries p ON p.id = e.parent_entry_id';

    public function __construct(private PDO $db) {}

    /** The pick row only. $lock takes a row lock (FOR UPDATE); only meaningful inside a transaction. */
    public function find(int $id, bool $lock = false): ?array {
        $stmt = $this->db->prepare('SELECT id, edition_id, entry_id, label, accent, position
            FROM anaa_community_picks WHERE id = :id LIMIT 1' . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function findByEntry(int $editionId, int $entryId): ?array {
        $stmt = $this->db->prepare('SELECT id, edition_id, entry_id, label, accent, position
            FROM anaa_community_picks WHERE edition_id = :edition_id AND entry_id = :entry_id LIMIT 1');
        $stmt->execute([':edition_id' => $editionId, ':entry_id' => $entryId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function findView(int $id): ?array {
        $stmt = $this->db->prepare('SELECT ' . self::SELECT . ' ' . self::FROM . ' WHERE cp.id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** In display order. */
    public function forEdition(int $editionId): array {
        $stmt = $this->db->prepare('SELECT ' . self::SELECT . ' ' . self::FROM
            . ' WHERE cp.edition_id = :edition_id ORDER BY cp.position ASC, cp.id ASC');
        $stmt->execute([':edition_id' => $editionId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<int> pick ids in display order */
    public function idsForEdition(int $editionId): array {
        $stmt = $this->db->prepare('SELECT id FROM anaa_community_picks
            WHERE edition_id = :edition_id ORDER BY position ASC, id ASC');
        $stmt->execute([':edition_id' => $editionId]);

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    public function countForEdition(int $editionId): int {
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM anaa_community_picks WHERE edition_id = :edition_id');
        $stmt->execute([':edition_id' => $editionId]);

        return (int) $stmt->fetchColumn();
    }

    public function nextPosition(int $editionId): int {
        $stmt = $this->db->prepare('SELECT COALESCE(MAX(position), 0) + 1 FROM anaa_community_picks WHERE edition_id = :edition_id');
        $stmt->execute([':edition_id' => $editionId]);

        return (int) $stmt->fetchColumn();
    }

    /** Throws a PDOException (code 1062) if the entry is already a pick of the edition. */
    public function insert(array $row): int {
        $this->db->prepare('INSERT INTO anaa_community_picks (edition_id, entry_id, label, accent, position, added_by)
            VALUES (:edition_id, :entry_id, :label, :accent, :position, :added_by)')
            ->execute([
                ':edition_id' => $row['edition_id'],
                ':entry_id' => $row['entry_id'],
                ':label' => $row['label'],
                ':accent' => $row['accent'],
                ':position' => $row['position'],
                ':added_by' => $row['added_by'],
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
            $this->db->prepare('UPDATE anaa_community_picks SET ' . implode(', ', $sets) . ' WHERE id = :id')->execute($params);
        }
    }

    public function delete(int $id): void {
        $this->db->prepare('DELETE FROM anaa_community_picks WHERE id = :id')->execute([':id' => $id]);
    }

    /** Position 1, 2, 3... in the order given. */
    public function setPositions(array $ids): void {
        $stmt = $this->db->prepare('UPDATE anaa_community_picks SET position = :position WHERE id = :id');

        foreach (array_values($ids) as $index => $id) {
            $stmt->execute([':position' => $index + 1, ':id' => (int) $id]);
        }
    }

    // =========================================================================
    // The picker: catalogue entries that can still be picked
    // =========================================================================
    /** Non-archived entries of any type that are not already a pick of the edition. Filters: q, entry_type. */
    public function searchAvailable(int $editionId, array $filters, int $offset, int $limit): array {
        $params = [':edition_id' => $editionId];
        $where = $this->availableWhere($filters, $params);
        $stmt = $this->db->prepare('SELECT e.id, e.entry_type, e.parent_entry_id, e.title, e.release_date, e.image,
                e.description, e.attributes, e.archived_at, p.title AS parent_title
            FROM anaa_entries e LEFT JOIN anaa_entries p ON p.id = e.parent_entry_id' . $where
            . ' ORDER BY e.title ASC, e.id ASC LIMIT :limit OFFSET :offset');

        foreach ($params as $name => $value) {
            $stmt->bindValue($name, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }

        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function countAvailable(int $editionId, array $filters): int {
        $params = [':edition_id' => $editionId];
        $where = $this->availableWhere($filters, $params);
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM anaa_entries e' . $where);

        foreach ($params as $name => $value) {
            $stmt->bindValue($name, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }

        $stmt->execute();

        return (int) $stmt->fetchColumn();
    }

    private function availableWhere(array $filters, array &$params): string {
        $where = [
            'e.archived_at IS NULL',
            'NOT EXISTS (SELECT 1 FROM anaa_community_picks cp WHERE cp.edition_id = :edition_id AND cp.entry_id = e.id)',
        ];

        if (!empty($filters['q'])) {
            // LIKE wildcards typed by the admin are escaped so they match literally.
            $where[] = 'e.title LIKE :q';
            $params[':q'] = '%' . addcslashes((string) $filters['q'], '%_\\') . '%';
        }

        if (!empty($filters['entry_type'])) {
            $where[] = 'e.entry_type = :entry_type';
            $params[':entry_type'] = (string) $filters['entry_type'];
        }

        return ' WHERE ' . implode(' AND ', $where);
    }
}