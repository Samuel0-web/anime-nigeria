<?php
namespace App\Models;

use PDO;

class AncaNomination {
    public function __construct(private PDO $db) {}

    public function insert(int $editionId, int $categoryId, int $nominatorId, int $nomineeId, ?string $reason): void {
        $this->db->prepare('INSERT INTO anca_nominations (edition_id, category_id, nominator_id, nominee_id, reason)
            VALUES (:edition_id, :category_id, :nominator_id, :nominee_id, :reason)')
            ->execute([
                ':edition_id' => $editionId,
                ':category_id' => $categoryId,
                ':nominator_id' => $nominatorId,
                ':nominee_id' => $nomineeId,
                ':reason' => $reason,
            ]);
    }

    public function findFor(int $categoryId, int $nominatorId, bool $lock = false): ?array {
        $stmt = $this->db->prepare('SELECT nominee_id, reason FROM anca_nominations
            WHERE category_id = :category_id AND nominator_id = :nominator_id LIMIT 1'
            . ($lock ? ' LOCK IN SHARE MODE' : ''));
        $stmt->execute([':category_id' => $categoryId, ':nominator_id' => $nominatorId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** The member's own nominations only. A removed nominee comes back with a null id. */
    public function forNominator(int $editionId, int $nominatorId): array {
        $stmt = $this->db->prepare('SELECT n.category_id, n.reason, u.id, u.fullname, u.username, u.avatar
            FROM anca_nominations n
            LEFT JOIN users u ON u.id = n.nominee_id AND u.deleted_at IS NULL
            WHERE n.edition_id = :edition_id AND n.nominator_id = :nominator_id');
        $stmt->execute([':edition_id' => $editionId, ':nominator_id' => $nominatorId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}