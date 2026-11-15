<?php
namespace App\Models;
use PDO;

class AnaaNomination {
    public function __construct(private PDO $db) {}

    /** Throws a PDOException (code 1062) when that member already nominated in the category that day. */
    public function insert(int $editionId, int $categoryId, int $potentialNomineeId, int $userId, string $day): int {
        $this->db->prepare('INSERT INTO anaa_nominations (edition_id, category_id, potential_nominee_id, user_id, nomination_day)
            VALUES (:edition_id, :category_id, :potential_nominee_id, :user_id, :day)')
            ->execute([
                ':edition_id' => $editionId,
                ':category_id' => $categoryId,
                ':potential_nominee_id' => $potentialNomineeId,
                ':user_id' => $userId,
                ':day' => $day,
            ]);

        return (int) $this->db->lastInsertId();
    }

    public function findDay(int $editionId, int $categoryId, int $userId, string $day): ?array {
        $stmt = $this->db->prepare('SELECT id, potential_nominee_id FROM anaa_nominations
            WHERE edition_id = :edition_id AND category_id = :category_id AND user_id = :user_id AND nomination_day = :day LIMIT 1');
        $stmt->execute([':edition_id' => $editionId, ':category_id' => $categoryId, ':user_id' => $userId, ':day' => $day]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** @return list<array{category_id: int|string, potential_nominee_id: int|string}> */
    public function forUserDay(int $editionId, int $userId, string $day): array {
        $stmt = $this->db->prepare('SELECT category_id, potential_nominee_id FROM anaa_nominations
            WHERE edition_id = :edition_id AND user_id = :user_id AND nomination_day = :day');
        $stmt->execute([':edition_id' => $editionId, ':user_id' => $userId, ':day' => $day]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }


    /** @return array<int, array{total: int, members: int}> potential nominee id => submissions and distinct members */
    public function liveCounts(int $editionId): array {
        $stmt = $this->db->prepare('SELECT potential_nominee_id, COUNT(*) AS total, COUNT(DISTINCT user_id) AS members
            FROM anaa_nominations WHERE edition_id = :edition_id GROUP BY potential_nominee_id');
        $stmt->execute([':edition_id' => $editionId]);
        $counts = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $counts[(int) $row['potential_nominee_id']] = ['total' => (int) $row['total'], 'members' => (int) $row['members']];
        }

        return $counts;
    }
}