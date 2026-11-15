<?php
namespace App\Models;
use PDO;

class AnaaNominationSnapshot {
    public function __construct(private PDO $db) {}

    public function existsFor(int $editionId): bool {
        $stmt = $this->db->prepare('SELECT 1 FROM anaa_nomination_snapshots WHERE edition_id = :edition_id LIMIT 1');
        $stmt->execute([':edition_id' => $editionId]);

        return $stmt->fetchColumn() !== false;
    }

    public function insert(array $row): void {
        $this->db->prepare('INSERT INTO anaa_nomination_snapshots
                (edition_id, category_id, potential_nominee_id, nomination_count, distinct_members,
                 rank_position, official_limit, qualifies, is_cutoff_tie, generated_by)
            VALUES (:edition_id, :category_id, :potential_nominee_id, :nomination_count, :distinct_members,
                 :rank_position, :official_limit, :qualifies, :is_cutoff_tie, :generated_by)')
            ->execute([
                ':edition_id' => $row['edition_id'],
                ':category_id' => $row['category_id'],
                ':potential_nominee_id' => $row['potential_nominee_id'],
                ':nomination_count' => $row['nomination_count'],
                ':distinct_members' => $row['distinct_members'],
                ':rank_position' => $row['rank_position'],
                ':official_limit' => $row['official_limit'],
                ':qualifies' => $row['qualifies'] ? 1 : 0,
                ':is_cutoff_tie' => $row['is_cutoff_tie'] ? 1 : 0,
                ':generated_by' => $row['generated_by'],
            ]);
    }

    /** Snapshot rows with the entry details needed to show and to freeze a ballot. */
    public function forEdition(int $editionId): array {
        $stmt = $this->db->prepare('SELECT s.id, s.category_id, s.potential_nominee_id, s.nomination_count,
                s.distinct_members, s.rank_position, s.official_limit, s.qualifies, s.is_cutoff_tie, s.generated_at,
                pn.entry_id, e.title, e.image, p.title AS parent_title
            FROM anaa_nomination_snapshots s
            INNER JOIN anaa_potential_nominees pn ON pn.id = s.potential_nominee_id
            INNER JOIN anaa_entries e ON e.id = pn.entry_id
            LEFT JOIN anaa_entries p ON p.id = e.parent_entry_id
            WHERE s.edition_id = :edition_id
            ORDER BY s.category_id, s.rank_position, e.title, s.id');
        $stmt->execute([':edition_id' => $editionId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}