<?php
namespace App\Models;
use PDO;

class AnaaWinnerResolution {
    public function __construct(private PDO $db) {}

    /** @return array<int, array<string, mixed>> category id => resolution */
    public function forEdition(int $editionId): array {
        $stmt = $this->db->prepare('SELECT id, edition_id, category_id, revision_id, method, selected_nominee_id, reason,
                recorded_by, recorded_at, confirmed_by, confirmed_at
            FROM anaa_winner_resolutions WHERE edition_id = :edition_id');
        $stmt->execute([':edition_id' => $editionId]);
        $rows = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[(int) $row['category_id']] = $row;
        }

        return $rows;
    }

    public function find(int $editionId, int $categoryId): ?array {
        return $this->forEdition($editionId)[$categoryId] ?? null;
    }

    /** Records (or replaces) the selection and clears any earlier confirmation. */
    public function record(int $editionId, int $categoryId, int $revisionId, int $selectedNomineeId, string $reason, ?int $userId, string $at): void {
        $this->db->prepare('INSERT INTO anaa_winner_resolutions
                (edition_id, category_id, revision_id, selected_nominee_id, reason, recorded_by, recorded_at)
            VALUES (:edition_id, :category_id, :revision_id, :selected, :reason, :user, :at)
            ON DUPLICATE KEY UPDATE revision_id = VALUES(revision_id), selected_nominee_id = VALUES(selected_nominee_id),
                reason = VALUES(reason), recorded_by = VALUES(recorded_by), recorded_at = VALUES(recorded_at),
                confirmed_by = NULL, confirmed_at = NULL')
            ->execute([
                ':edition_id' => $editionId,
                ':category_id' => $categoryId,
                ':revision_id' => $revisionId,
                ':selected' => $selectedNomineeId,
                ':reason' => $reason,
                ':user' => $userId,
                ':at' => $at,
            ]);
    }

    /** Confirms once. Returns false if it was already confirmed. */
    public function confirm(int $id, ?int $userId, string $at): bool {
        $stmt = $this->db->prepare('UPDATE anaa_winner_resolutions SET confirmed_by = :user, confirmed_at = :at
            WHERE id = :id AND confirmed_at IS NULL');
        $stmt->execute([':user' => $userId, ':at' => $at, ':id' => $id]);

        return $stmt->rowCount() === 1;
    }
}