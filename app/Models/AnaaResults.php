<?php
namespace App\Models;
use PDO;

class AnaaResults {
    public function __construct(private PDO $db) {}

    public function latestRevision(int $editionId): ?array {
        $stmt = $this->db->prepare('SELECT id, edition_id, revision, reason, invalidation_id, created_at, confirmed_at, confirmed_by
            FROM anaa_result_revisions WHERE edition_id = :edition_id ORDER BY revision DESC LIMIT 1');
        $stmt->execute([':edition_id' => $editionId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function revisions(int $editionId): array {
        $stmt = $this->db->prepare('SELECT id, revision, reason, invalidation_id, created_at, confirmed_at
            FROM anaa_result_revisions WHERE edition_id = :edition_id ORDER BY revision ASC');
        $stmt->execute([':edition_id' => $editionId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function nextNumber(int $editionId): int {
        $stmt = $this->db->prepare('SELECT COALESCE(MAX(revision), 0) + 1 FROM anaa_result_revisions WHERE edition_id = :edition_id');
        $stmt->execute([':edition_id' => $editionId]);

        return (int) $stmt->fetchColumn();
    }

    public function createRevision(int $editionId, int $revision, string $reason, ?int $invalidationId, ?int $userId): int {
        $this->db->prepare('INSERT INTO anaa_result_revisions (edition_id, revision, reason, invalidation_id, created_by)
            VALUES (:edition_id, :revision, :reason, :invalidation_id, :created_by)')
            ->execute([
                ':edition_id' => $editionId,
                ':revision' => $revision,
                ':reason' => $reason,
                ':invalidation_id' => $invalidationId,
                ':created_by' => $userId,
            ]);

        return (int) $this->db->lastInsertId();
    }

    public function insertCategory(array $row): void {
        $this->db->prepare('INSERT INTO anaa_result_categories
                (revision_id, category_id, total_votes, distinct_voters, outcome, leader_nominee_id, needs_review, review_note)
            VALUES (:revision_id, :category_id, :total_votes, :distinct_voters, :outcome, :leader_nominee_id, :needs_review, :review_note)')
            ->execute([
                ':revision_id' => $row['revision_id'],
                ':category_id' => $row['category_id'],
                ':total_votes' => $row['total_votes'],
                ':distinct_voters' => $row['distinct_voters'],
                ':outcome' => $row['outcome'],
                ':leader_nominee_id' => $row['leader_nominee_id'],
                ':needs_review' => $row['needs_review'] ? 1 : 0,
                ':review_note' => $row['review_note'],
            ]);
    }

    public function insertNominee(array $row): void {
        $this->db->prepare('INSERT INTO anaa_results
                (revision_id, category_id, stage, runoff_id, official_nominee_id, votes, distinct_voters, rank_position, percent, margin)
            VALUES (:revision_id, :category_id, :stage, :runoff_id, :official_nominee_id, :votes, :distinct_voters, :rank_position, :percent, :margin)')
            ->execute([
                ':revision_id' => $row['revision_id'],
                ':category_id' => $row['category_id'],
                ':stage' => $row['stage'],
                ':runoff_id' => $row['runoff_id'],
                ':official_nominee_id' => $row['official_nominee_id'],
                ':votes' => $row['votes'],
                ':distinct_voters' => $row['distinct_voters'],
                ':rank_position' => $row['rank_position'],
                ':percent' => $row['percent'],
                ':margin' => $row['margin'],
            ]);
    }

    public function categories(int $revisionId): array {
        $stmt = $this->db->prepare('SELECT category_id, total_votes, distinct_voters, outcome, leader_nominee_id, needs_review, review_note
            FROM anaa_result_categories WHERE revision_id = :revision_id ORDER BY category_id');
        $stmt->execute([':revision_id' => $revisionId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function nominees(int $revisionId): array {
        $stmt = $this->db->prepare('SELECT category_id, stage, runoff_id, official_nominee_id, votes, distinct_voters,
                rank_position, percent, margin
            FROM anaa_results WHERE revision_id = :revision_id ORDER BY category_id, stage, rank_position, official_nominee_id');
        $stmt->execute([':revision_id' => $revisionId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Stamps the confirmation, once. Returns false if it was already confirmed. This is the only write to a revision row. */
    public function confirmRevision(int $revisionId, string $at, ?int $userId): bool {
        $stmt = $this->db->prepare('UPDATE anaa_result_revisions SET confirmed_at = :at, confirmed_by = :user
            WHERE id = :id AND confirmed_at IS NULL');
        $stmt->execute([':at' => $at, ':user' => $userId, ':id' => $revisionId]);

        return $stmt->rowCount() === 1;
    }
}