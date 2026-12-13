<?php
namespace App\Models;
use PDO;

/** Frozen edition payloads. Insert and read only: the database triggers refuse UPDATE and DELETE. */
class AnaaEditionSnapshot {
    public function __construct(private PDO $db) {}

    /** Throws a PDOException (code 1062) if the edition already has a snapshot of this kind. */
    public function insert(int $editionId, string $kind, string $payload, string $checksum, ?int $userId): void {
        $this->db->prepare('INSERT INTO anaa_edition_snapshots (edition_id, kind, payload, checksum, created_by)
            VALUES (:edition_id, :kind, :payload, :checksum, :created_by)')
            ->execute([':edition_id' => $editionId, ':kind' => $kind, ':payload' => $payload,
                ':checksum' => $checksum, ':created_by' => $userId]);
    }

    /** The stored checksum and whether the stored payload still matches it, without loading the payload. */
    public function integrity(int $editionId, string $kind): ?array {
        $stmt = $this->db->prepare('SELECT checksum, (SHA2(payload, 256) = checksum) AS intact
            FROM anaa_edition_snapshots WHERE edition_id = :edition_id AND kind = :kind LIMIT 1');
        $stmt->execute([':edition_id' => $editionId, ':kind' => $kind]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function payload(int $editionId, string $kind): ?string {
        $stmt = $this->db->prepare('SELECT payload FROM anaa_edition_snapshots
            WHERE edition_id = :edition_id AND kind = :kind LIMIT 1');
        $stmt->execute([':edition_id' => $editionId, ':kind' => $kind]);
        $value = $stmt->fetchColumn();

        return $value === false ? null : (string) $value;
    }

    /** @return list<int> */
    public function editionIds(string $kind): array {
        $stmt = $this->db->prepare('SELECT edition_id FROM anaa_edition_snapshots WHERE kind = :kind ORDER BY edition_id');
        $stmt->execute([':kind' => $kind]);

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** True when any snapshot contains this text. Used with a file hash, which has no LIKE wildcards. */
    public function mentions(string $needle): bool {
        $stmt = $this->db->prepare('SELECT 1 FROM anaa_edition_snapshots WHERE payload LIKE :needle LIMIT 1');
        $stmt->execute([':needle' => '%' . $needle . '%']);
        return $stmt->fetchColumn() !== false;
    }
}