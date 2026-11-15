<?php
namespace App\Models;
use PDO;

class AnaaVoteInvalidation {
    public function __construct(private PDO $db) {}

    /**
     * The idempotency gate. Inserts the ledger row for this edition, member and ban, or returns null if
     * that exact ban was already processed. Call inside the invalidation transaction, before deleting.
     */
    public function claim(int $editionId, int $userId, string $banMarker): ?int {
        try {
            $this->db->prepare('INSERT INTO anaa_vote_invalidations (edition_id, user_id, ban_marker)
                VALUES (:edition_id, :user_id, :ban_marker)')
                ->execute([':edition_id' => $editionId, ':user_id' => $userId, ':ban_marker' => $banMarker]);

            return (int) $this->db->lastInsertId();
        } catch (\PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                return null;
            }

            throw $e;
        }
    }

    public function finish(int $id, int $votes, int $runoffVotes, string $detail): void {
        $this->db->prepare('UPDATE anaa_vote_invalidations SET votes_deleted = :votes, runoff_votes_deleted = :runoff, detail = :detail
            WHERE id = :id')
            ->execute([':votes' => $votes, ':runoff' => $runoffVotes, ':detail' => $detail, ':id' => $id]);
    }

    /** Banned members who still have votes in an edition that is in the voting phase. @return list<int> */
    public function candidates(int $limit): array {
        $stmt = $this->db->prepare("SELECT u.id FROM users u WHERE u.banned_at IS NOT NULL AND (
                EXISTS (SELECT 1 FROM anaa_votes v INNER JOIN anaa_editions e ON e.id = v.edition_id
                    WHERE v.user_id = u.id AND e.phase = 'voting')
                OR EXISTS (SELECT 1 FROM anaa_runoff_votes rv INNER JOIN anaa_editions e ON e.id = rv.edition_id
                    WHERE rv.user_id = u.id AND e.phase = 'voting'))
            ORDER BY u.id LIMIT :limit");
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }
}