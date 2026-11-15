<?php
namespace App\Models;
use PDO;

class AnaaPotentialNominee {
    private const SELECT = 'pn.id, pn.edition_id, pn.category_id, pn.entry_id, pn.position,
        e.entry_type, e.title, e.image, e.attributes, e.release_date, e.archived_at,
        p.title AS parent_title, el.is_eligible, el.is_new';

    private const FROM = 'FROM anaa_potential_nominees pn
        INNER JOIN anaa_entries e ON e.id = pn.entry_id
        LEFT JOIN anaa_entries p ON p.id = e.parent_entry_id
        LEFT JOIN anaa_entry_eligibility el ON el.entry_id = pn.entry_id AND el.edition_id = pn.edition_id';

    public function __construct(private PDO $db) {}

    public function forEdition(int $editionId): array {
        $stmt = $this->db->prepare('SELECT ' . self::SELECT . ' ' . self::FROM
            . ' WHERE pn.edition_id = :edition_id ORDER BY pn.category_id, pn.position, pn.id');
        $stmt->execute([':edition_id' => $editionId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function forCategory(int $categoryId): array {
        $stmt = $this->db->prepare('SELECT ' . self::SELECT . ' ' . self::FROM
            . ' WHERE pn.category_id = :category_id ORDER BY pn.position, pn.id');
        $stmt->execute([':category_id' => $categoryId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** A candidate, only if it belongs to that category (so a member cannot pick another category's id). */
    public function findInCategory(int $categoryId, int $id): ?array {
        $stmt = $this->db->prepare('SELECT id, edition_id, category_id, entry_id, position FROM anaa_potential_nominees
            WHERE category_id = :category_id AND id = :id LIMIT 1');
        $stmt->execute([':category_id' => $categoryId, ':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** @return list<int> */
    public function entryIdsForCategory(int $categoryId): array {
        $stmt = $this->db->prepare('SELECT entry_id FROM anaa_potential_nominees WHERE category_id = :category_id');
        $stmt->execute([':category_id' => $categoryId]);

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return array<int, int> category id => candidates */
    public function countByCategory(int $editionId): array {
        $stmt = $this->db->prepare('SELECT category_id, COUNT(*) AS total FROM anaa_potential_nominees
            WHERE edition_id = :edition_id GROUP BY category_id');
        $stmt->execute([':edition_id' => $editionId]);
        $counts = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $counts[(int) $row['category_id']] = (int) $row['total'];
        }

        return $counts;
    }

    public function nextPosition(int $categoryId): int {
        $stmt = $this->db->prepare('SELECT COALESCE(MAX(position), 0) + 1 FROM anaa_potential_nominees WHERE category_id = :category_id');
        $stmt->execute([':category_id' => $categoryId]);

        return (int) $stmt->fetchColumn();
    }

    public function add(int $editionId, int $categoryId, int $entryId, int $position, ?int $userId): int {
        $this->db->prepare('INSERT INTO anaa_potential_nominees (edition_id, category_id, entry_id, position, added_by)
            VALUES (:edition_id, :category_id, :entry_id, :position, :added_by)')
            ->execute([
                ':edition_id' => $editionId,
                ':category_id' => $categoryId,
                ':entry_id' => $entryId,
                ':position' => $position,
                ':added_by' => $userId,
            ]);

        return (int) $this->db->lastInsertId();
    }

    /** @param list<int> $entryIds @return int how many rows were removed */
    public function remove(int $categoryId, array $entryIds): int {
        if ($entryIds === []) {
            return 0;
        }

        $marks = implode(',', array_fill(0, count($entryIds), '?'));
        $stmt = $this->db->prepare("DELETE FROM anaa_potential_nominees WHERE category_id = ? AND entry_id IN ({$marks})");
        $stmt->execute([$categoryId, ...array_values($entryIds)]);

        return $stmt->rowCount();
    }
}