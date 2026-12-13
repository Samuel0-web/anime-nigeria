<?php
namespace App\Models;
use PDO;

class AnaaCommState {
    public function __construct(private PDO $db) {}

    /** @return array<string, array{last_message_at: ?string, last_periodic_slot: int}> keyed by stream */
    public function forEdition(int $editionId): array {
        $stmt = $this->db->prepare('SELECT stream, last_message_at, last_periodic_slot
            FROM anaa_comm_state WHERE edition_id = :edition_id');
        $stmt->execute([':edition_id' => $editionId]);
        $state = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $state[(string) $row['stream']] = [
                'last_message_at' => $row['last_message_at'],
                'last_periodic_slot' => (int) $row['last_periodic_slot'],
            ];
        }

        return $state;
    }

    /**
     * Records that a message of the stream went out ($messageAt, UTC, or null to leave it as it is) and/or that
     * periodic slot $slot was handled. The slot only ever moves forward.
     */
    public function record(int $editionId, string $stream, ?string $messageAt, int $slot = 0): void {
        $this->db->prepare('INSERT INTO anaa_comm_state (edition_id, stream, last_message_at, last_periodic_slot)
            VALUES (:edition_id, :stream, :message_at, :slot)
            ON DUPLICATE KEY UPDATE last_message_at = COALESCE(VALUES(last_message_at), last_message_at),
                last_periodic_slot = GREATEST(last_periodic_slot, VALUES(last_periodic_slot))')
            ->execute([
                ':edition_id' => $editionId,
                ':stream' => $stream,
                ':message_at' => $messageAt,
                ':slot' => max(0, $slot),
            ]);
    }
}