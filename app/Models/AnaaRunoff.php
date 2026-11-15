<?php
namespace App\Models;
use PDO;

class AnaaRunoff {
    private const COLUMNS = 'id, edition_id, category_id, first_day, last_day, opens_at, closes_at, closed_early_at,
        closed_early_reason, voter_scope, trigger_revision_id, start_reason, needs_review, review_note, review_decision, review_reason,
        reviewed_at, review_revision_id';

    public function __construct(private PDO $db) {}

    /** @return array<int, array<string, mixed>> category id => runoff row (at most one per category) */
    public function forEdition(int $editionId): array {
        $stmt = $this->db->prepare('SELECT ' . self::COLUMNS . ' FROM anaa_runoffs WHERE edition_id = :edition_id');
        $stmt->execute([':edition_id' => $editionId]);
        $runoffs = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $runoffs[(int) $row['category_id']] = $row;
        }

        return $runoffs;
    }

    public function find(int $id): ?array {
        $stmt = $this->db->prepare('SELECT ' . self::COLUMNS . ' FROM anaa_runoffs WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** Throws a PDOException (code 1062) if the category already has a runoff. */
    public function create(array $row): int {
        $this->db->prepare('INSERT INTO anaa_runoffs
                (edition_id, category_id, first_day, last_day, opens_at, closes_at, voter_scope, trigger_revision_id, started_by, start_reason)
            VALUES (:edition_id, :category_id, :first_day, :last_day, :opens_at, :closes_at, :voter_scope, :trigger_revision_id, :started_by, :start_reason)')
            ->execute([
                ':edition_id' => $row['edition_id'],
                ':category_id' => $row['category_id'],
                ':first_day' => $row['first_day'],
                ':last_day' => $row['last_day'],
                ':opens_at' => $row['opens_at'],
                ':closes_at' => $row['closes_at'],
                ':voter_scope' => $row['voter_scope'],
                ':trigger_revision_id' => $row['trigger_revision_id'],
                ':started_by' => $row['started_by'],
                ':start_reason' => $row['start_reason'],
            ]);

        return (int) $this->db->lastInsertId();
    }

    public function addNominee(int $runoffId, int $categoryId, int $officialNomineeId, int $originalVotes): void {
        $this->db->prepare('INSERT INTO anaa_runoff_nominees (runoff_id, category_id, official_nominee_id, original_votes)
            VALUES (:runoff_id, :category_id, :official_nominee_id, :original_votes)')
            ->execute([
                ':runoff_id' => $runoffId,
                ':category_id' => $categoryId,
                ':official_nominee_id' => $officialNomineeId,
                ':original_votes' => $originalVotes,
            ]);
    }

    /** @return list<array<string, mixed>> the runoff ballot in ballot order (id is the official nominee id) */
    public function ballot(int $runoffId): array {
        $stmt = $this->db->prepare('SELECT rn.official_nominee_id AS id, rn.original_votes, o.title, o.parent_title, o.image
            FROM anaa_runoff_nominees rn
            INNER JOIN anaa_official_nominees o ON o.id = rn.official_nominee_id
            WHERE rn.runoff_id = :runoff_id ORDER BY o.position, o.id');
        $stmt->execute([':runoff_id' => $runoffId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<int, array{votes: int, voters: int}> ballot nominee id => runoff votes (zero included) */
    public function tally(int $runoffId): array {
        $stmt = $this->db->prepare('SELECT rn.official_nominee_id, COUNT(rv.id) AS votes, COUNT(DISTINCT rv.user_id) AS voters
            FROM anaa_runoff_nominees rn
            LEFT JOIN anaa_runoff_votes rv ON rv.runoff_id = rn.runoff_id AND rv.official_nominee_id = rn.official_nominee_id
            WHERE rn.runoff_id = :runoff_id GROUP BY rn.official_nominee_id');
        $stmt->execute([':runoff_id' => $runoffId]);
        $tally = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $tally[(int) $row['official_nominee_id']] = ['votes' => (int) $row['votes'], 'voters' => (int) $row['voters']];
        }

        return $tally;
    }

    public function countVotesForUser(int $editionId, int $userId): int {
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM anaa_runoff_votes WHERE edition_id = :edition_id AND user_id = :user_id');
        $stmt->execute([':edition_id' => $editionId, ':user_id' => $userId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Deletes the member's runoff votes in the edition. Only the ban invalidation calls this, inside its
     * transaction. The runoff itself and its ballot are never touched.
     *
     * @return array<int, int> runoff id => votes removed
     */
    public function deleteVotesForUser(int $editionId, int $userId): array {
        $stmt = $this->db->prepare('SELECT runoff_id, COUNT(*) AS total FROM anaa_runoff_votes
            WHERE edition_id = :edition_id AND user_id = :user_id GROUP BY runoff_id');
        $stmt->execute([':edition_id' => $editionId, ':user_id' => $userId]);
        $removed = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $removed[(int) $row['runoff_id']] = (int) $row['total'];
        }

        if ($removed !== []) {
            $this->db->prepare('DELETE FROM anaa_runoff_votes WHERE edition_id = :edition_id AND user_id = :user_id')
                ->execute([':edition_id' => $editionId, ':user_id' => $userId]);
        }

        return $removed;
    }

    /** Flags a runoff for explicit review. Any earlier keep or void decision stays on record until replaced. */
    public function markNeedsReview(int $runoffId, string $note): void {
        $this->db->prepare('UPDATE anaa_runoffs SET needs_review = 1, review_note = :note WHERE id = :id')
            ->execute([':note' => mb_substr($note, 0, 255), ':id' => $runoffId]);
    }

    /** Records an explicit keep or void decision against a revision and clears the review flag. */
    public function recordReview(int $id, string $decision, string $reason, ?int $userId, string $at, int $revisionId): void {
        if (!in_array($decision, ['kept', 'voided'], true)) {
            throw new \InvalidArgumentException('Unknown decision.');
        }

        $this->db->prepare('UPDATE anaa_runoffs SET review_decision = :decision, review_reason = :reason, reviewed_by = :user,
                reviewed_at = :at, review_revision_id = :revision, needs_review = 0, review_note = NULL
            WHERE id = :id')
            ->execute([':decision' => $decision, ':reason' => $reason, ':user' => $userId, ':at' => $at,
                ':revision' => $revisionId, ':id' => $id]);
    }

    public function setReviewRevision(int $id, int $revisionId): void {
        $this->db->prepare('UPDATE anaa_runoffs SET review_revision_id = :revision WHERE id = :id')
            ->execute([':revision' => $revisionId, ':id' => $id]);
    }

    /** Ends a runoff now. False when it was already closed early (so a replay changes nothing). */
    public function closeEarly(int $id, string $at, int $userId, string $reason): bool {
        $stmt = $this->db->prepare('UPDATE anaa_runoffs SET closed_early_at = :at, closed_early_by = :user, closed_early_reason = :reason
            WHERE id = :id AND closed_early_at IS NULL');
        $stmt->execute([':at' => $at, ':user' => $userId, ':reason' => $reason, ':id' => $id]);

        return $stmt->rowCount() === 1;
    }

    /** Throws a PDOException (code 1062) when the member already voted in this runoff that day. */
    public function insertVote(int $editionId, int $runoffId, int $officialNomineeId, int $userId, string $day): int {
        $this->db->prepare('INSERT INTO anaa_runoff_votes (edition_id, runoff_id, official_nominee_id, user_id, vote_day)
            VALUES (:edition_id, :runoff_id, :official_nominee_id, :user_id, :day)')
            ->execute([
                ':edition_id' => $editionId,
                ':runoff_id' => $runoffId,
                ':official_nominee_id' => $officialNomineeId,
                ':user_id' => $userId,
                ':day' => $day,
            ]);

        return (int) $this->db->lastInsertId();
    }

    public function findVoteDay(int $runoffId, int $userId, string $day): ?array {
        $stmt = $this->db->prepare('SELECT id, official_nominee_id FROM anaa_runoff_votes
            WHERE runoff_id = :runoff_id AND user_id = :user_id AND vote_day = :day LIMIT 1');
        $stmt->execute([':runoff_id' => $runoffId, ':user_id' => $userId, ':day' => $day]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** @return list<array{runoff_id: int|string, official_nominee_id: int|string, category_id: int|string}> */
    public function votesForUserDay(int $editionId, int $userId, string $day): array {
        $stmt = $this->db->prepare('SELECT rv.runoff_id, rv.official_nominee_id, r.category_id
            FROM anaa_runoff_votes rv INNER JOIN anaa_runoffs r ON r.id = rv.runoff_id
            WHERE rv.edition_id = :edition_id AND rv.user_id = :user_id AND rv.vote_day = :day');
        $stmt->execute([':edition_id' => $editionId, ':user_id' => $userId, ':day' => $day]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}