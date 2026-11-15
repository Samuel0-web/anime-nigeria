<?php
namespace App\Models;
use PDO;

class AnaaEntryEligibility {
    public function __construct(private PDO $db) {}

    public function find(int $editionId, int $entryId): ?array {
        $stmt = $this->db->prepare('SELECT id, edition_id, entry_id, is_eligible, is_new, note
            FROM anaa_entry_eligibility WHERE edition_id = :edition_id AND entry_id = :entry_id LIMIT 1');
        $stmt->execute([':edition_id' => $editionId, ':entry_id' => $entryId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function upsert(int $editionId, int $entryId, bool $eligible, bool $isNew, ?string $note, ?int $userId): void {
        $this->db->prepare('INSERT INTO anaa_entry_eligibility (edition_id, entry_id, is_eligible, is_new, note, created_by)
            VALUES (:edition_id, :entry_id, :is_eligible, :is_new, :note, :created_by)
            ON DUPLICATE KEY UPDATE is_eligible = VALUES(is_eligible), is_new = VALUES(is_new), note = VALUES(note)')
            ->execute([
                ':edition_id' => $editionId,
                ':entry_id' => $entryId,
                ':is_eligible' => $eligible ? 1 : 0,
                ':is_new' => $isNew ? 1 : 0,
                ':note' => $note,
                ':created_by' => $userId,
            ]);
    }

    /** Marks every eligible child (character, opening/ending, fight) of an anime ineligible. Returns how many changed. */
    public function cascadeIneligible(int $editionId, int $parentId): int {
        $stmt = $this->db->prepare('UPDATE anaa_entry_eligibility el
            INNER JOIN anaa_entries e ON e.id = el.entry_id
            SET el.is_eligible = 0
            WHERE el.edition_id = :edition_id AND e.parent_entry_id = :parent_id AND el.is_eligible = 1');
        $stmt->execute([':edition_id' => $editionId, ':parent_id' => $parentId]);

        return $stmt->rowCount();
    }
}