<?php
namespace App\Models;
use PDO;

class AnaaPhaseWindow {
    public function __construct(private PDO $db) {}

    /** @return array<string, array<string, mixed>> keyed by phase ('nominations', 'voting') */
    public function forEdition(int $editionId): array {
        $stmt = $this->db->prepare('SELECT id, edition_id, phase, first_day, last_day, opens_at, closes_at,
                closed_early_at, closed_early_reason, review_confirmed_at
            FROM anaa_phase_windows WHERE edition_id = :edition_id');
        $stmt->execute([':edition_id' => $editionId]);
        $windows = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $windows[(string) $row['phase']] = $row;
        }

        return $windows;
    }

    /** Creates the window or moves its dates. Early-close and review stamps are never touched here. */
    public function save(int $editionId, string $phase, string $firstDay, string $lastDay,
        string $opensAt, string $closesAt
    ): void {
        $this->db->prepare('INSERT INTO anaa_phase_windows
                (edition_id, phase, first_day, last_day, opens_at, closes_at)
            VALUES (:edition_id, :phase, :first_day, :last_day, :opens_at, :closes_at)
            ON DUPLICATE KEY UPDATE first_day = VALUES(first_day), last_day = VALUES(last_day),
                opens_at = VALUES(opens_at), closes_at = VALUES(closes_at)')
            ->execute([
                ':edition_id' => $editionId,
                ':phase' => $phase,
                ':first_day' => $firstDay,
                ':last_day' => $lastDay,
                ':opens_at' => $opensAt,
                ':closes_at' => $closesAt,
            ]);
    }


    /** Brings the close forward. The stored closes_at is untouched, so the original schedule stays on record. */
    public function closeEarly(int $editionId, string $phase, string $at, ?int $userId, ?string $reason): bool {
        $stmt = $this->db->prepare('UPDATE anaa_phase_windows
            SET closed_early_at = :at, closed_early_by = :user, closed_early_reason = :reason
            WHERE edition_id = :edition_id AND phase = :phase AND closed_early_at IS NULL');
        $stmt->execute([':at' => $at, ':user' => $userId, ':reason' => $reason, ':edition_id' => $editionId, ':phase' => $phase]);

        return $stmt->rowCount() === 1;
    }

    /** Stamps the manual review (official nominees confirmed, later results confirmed). Only once. */
    public function confirmReview(int $editionId, string $phase, string $at, ?int $userId): bool {
        $stmt = $this->db->prepare('UPDATE anaa_phase_windows SET review_confirmed_at = :at, review_confirmed_by = :user
            WHERE edition_id = :edition_id AND phase = :phase AND review_confirmed_at IS NULL');
        $stmt->execute([':at' => $at, ':user' => $userId, ':edition_id' => $editionId, ':phase' => $phase]);

        return $stmt->rowCount() === 1;
    }
}