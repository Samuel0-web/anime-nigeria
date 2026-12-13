<?php
namespace App\Models;
use PDO;

class AnaaVote {
    public function __construct(private PDO $db) {}

    /** Throws a PDOException (code 1062) when that member already voted in the category that day. */
    public function insert(int $editionId, int $categoryId, int $officialNomineeId, int $userId, string $day): int {
        $this->db->prepare('INSERT INTO anaa_votes (edition_id, category_id, official_nominee_id, user_id, vote_day)
            VALUES (:edition_id, :category_id, :official_nominee_id, :user_id, :day)')
            ->execute([
                ':edition_id' => $editionId,
                ':category_id' => $categoryId,
                ':official_nominee_id' => $officialNomineeId,
                ':user_id' => $userId,
                ':day' => $day,
            ]);

        return (int) $this->db->lastInsertId();
    }

    public function findDay(int $editionId, int $categoryId, int $userId, string $day): ?array {
        $stmt = $this->db->prepare('SELECT id, official_nominee_id FROM anaa_votes
            WHERE edition_id = :edition_id AND category_id = :category_id AND user_id = :user_id AND vote_day = :day LIMIT 1');
        $stmt->execute([':edition_id' => $editionId, ':category_id' => $categoryId, ':user_id' => $userId, ':day' => $day]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** @return list<array{category_id: int|string, official_nominee_id: int|string}> */
    public function forUserDay(int $editionId, int $userId, string $day): array {
        $stmt = $this->db->prepare('SELECT category_id, official_nominee_id FROM anaa_votes
            WHERE edition_id = :edition_id AND user_id = :user_id AND vote_day = :day');
        $stmt->execute([':edition_id' => $editionId, ':user_id' => $userId, ':day' => $day]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * The member's most recent saved vote in each category of the edition (the latest vote_day wins). One row per
     * category: the unique key allows a single vote per category per day.
     *
     * @return list<array{category_id: int|string, official_nominee_id: int|string}>
     */
    public function latestForUser(int $editionId, int $userId): array {
        $stmt = $this->db->prepare('SELECT v.category_id, v.official_nominee_id FROM anaa_votes v
            INNER JOIN (SELECT category_id, MAX(vote_day) AS last_day FROM anaa_votes
                WHERE edition_id = :inner_edition AND user_id = :inner_user GROUP BY category_id) m
                ON m.category_id = v.category_id AND m.last_day = v.vote_day
            WHERE v.edition_id = :edition_id AND v.user_id = :user_id');
        $stmt->execute([
            ':inner_edition' => $editionId, ':inner_user' => $userId,
            ':edition_id' => $editionId, ':user_id' => $userId,
        ]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * The member's current standing straight from the users table. Read inside the voting transaction,
     * so a ban that committed after the request began is still seen.
     */
    public function memberStanding(int $userId): ?array {
        $stmt = $this->db->prepare('SELECT id, banned_at, deleted_at, suspended_until FROM users WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** @return array<int, array{votes: int, voters: int}> official nominee id => submissions and distinct members */
    public function tally(int $editionId): array {
        $stmt = $this->db->prepare('SELECT official_nominee_id, COUNT(*) AS votes, COUNT(DISTINCT user_id) AS voters
            FROM anaa_votes WHERE edition_id = :edition_id GROUP BY official_nominee_id');
        $stmt->execute([':edition_id' => $editionId]);
        $tally = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $tally[(int) $row['official_nominee_id']] = ['votes' => (int) $row['votes'], 'voters' => (int) $row['voters']];
        }

        return $tally;
    }


    /** @return array<int, array{votes: int, voters: int}> category id => submissions and distinct members */
    public function categoryTotals(int $editionId): array {
        $stmt = $this->db->prepare('SELECT category_id, COUNT(*) AS votes, COUNT(DISTINCT user_id) AS voters
            FROM anaa_votes WHERE edition_id = :edition_id GROUP BY category_id');
        $stmt->execute([':edition_id' => $editionId]);
        $totals = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $totals[(int) $row['category_id']] = ['votes' => (int) $row['votes'], 'voters' => (int) $row['voters']];
        }

        return $totals;
    }

    public function countForUser(int $editionId, int $userId): int {
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM anaa_votes WHERE edition_id = :edition_id AND user_id = :user_id');
        $stmt->execute([':edition_id' => $editionId, ':user_id' => $userId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Deletes every original vote the member cast in the edition. Used only by the ban invalidation,
     * inside its transaction, and only while the edition is in the voting phase.
     *
     * @return array<int, int> category id => votes removed
     */
    public function deleteForUser(int $editionId, int $userId): array {
        $stmt = $this->db->prepare('SELECT category_id, COUNT(*) AS total FROM anaa_votes
            WHERE edition_id = :edition_id AND user_id = :user_id GROUP BY category_id');
        $stmt->execute([':edition_id' => $editionId, ':user_id' => $userId]);
        $removed = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $removed[(int) $row['category_id']] = (int) $row['total'];
        }

        if ($removed !== []) {
            $this->db->prepare('DELETE FROM anaa_votes WHERE edition_id = :edition_id AND user_id = :user_id')
                ->execute([':edition_id' => $editionId, ':user_id' => $userId]);
        }

        return $removed;
    }
    
    /** Has the member voted in this category in the original vote? (Used for the original_voters runoff scope.) */
    public function hasVoted(int $editionId, int $categoryId, int $userId): bool {
        $stmt = $this->db->prepare('SELECT 1 FROM anaa_votes
            WHERE edition_id = :edition_id AND category_id = :category_id AND user_id = :user_id LIMIT 1');
        $stmt->execute([':edition_id' => $editionId, ':category_id' => $categoryId, ':user_id' => $userId]);
        return $stmt->fetchColumn() !== false;
    }
}