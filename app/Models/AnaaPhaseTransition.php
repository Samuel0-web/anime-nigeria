<?php
namespace App\Models;
use PDO;

class AnaaPhaseTransition {
    public function __construct(private PDO $db) {}

    /** Throws a PDOException (code 1062) if the edition has already entered $to. */
    public function record(int $editionId, string $from, string $to, ?int $actorId, ?string $actorLabel, ?string $checklist): void {
        $this->db->prepare('INSERT INTO anaa_phase_transitions
                (edition_id, from_phase, to_phase, actor_user_id, actor_label, checklist)
            VALUES (:edition_id, :from_phase, :to_phase, :actor_id, :actor_label, :checklist)')
            ->execute([
                ':edition_id' => $editionId,
                ':from_phase' => $from,
                ':to_phase' => $to,
                ':actor_id' => $actorId,
                ':actor_label' => $actorLabel,
                ':checklist' => $checklist,
            ]);
    }
}