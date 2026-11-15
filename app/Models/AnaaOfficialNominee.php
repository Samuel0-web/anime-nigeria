<?php
namespace App\Models;
use PDO;

class AnaaOfficialNominee {
    public function __construct(private PDO $db) {}

    public function insert(array $row): int {
        $this->db->prepare('INSERT INTO anaa_official_nominees
                (edition_id, category_id, entry_id, snapshot_id, position, title, parent_title, image,
                 nomination_count, distinct_members, rank_position, selection_source, exception_reason, confirmed_by)
            VALUES (:edition_id, :category_id, :entry_id, :snapshot_id, :position, :title, :parent_title, :image,
                 :nomination_count, :distinct_members, :rank_position, :selection_source, :exception_reason, :confirmed_by)')
            ->execute([
                ':edition_id' => $row['edition_id'],
                ':category_id' => $row['category_id'],
                ':entry_id' => $row['entry_id'],
                ':snapshot_id' => $row['snapshot_id'],
                ':position' => $row['position'],
                ':title' => $row['title'],
                ':parent_title' => $row['parent_title'],
                ':image' => $row['image'],
                ':nomination_count' => $row['nomination_count'],
                ':distinct_members' => $row['distinct_members'],
                ':rank_position' => $row['rank_position'],
                ':selection_source' => $row['selection_source'],
                ':exception_reason' => $row['exception_reason'],
                ':confirmed_by' => $row['confirmed_by'],
            ]);

        return (int) $this->db->lastInsertId();
    }

    public function forEdition(int $editionId): array {
        $stmt = $this->db->prepare('SELECT id, edition_id, category_id, entry_id, snapshot_id, position, title, parent_title,
                image, nomination_count, distinct_members, rank_position, selection_source, exception_reason, confirmed_at
            FROM anaa_official_nominees WHERE edition_id = :edition_id ORDER BY category_id, position, id');
        $stmt->execute([':edition_id' => $editionId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }


    /** A nominee, only if it belongs to that category (so an id from another category is refused). */
    public function findInCategory(int $categoryId, int $id): ?array {
        $stmt = $this->db->prepare('SELECT id, edition_id, category_id, entry_id, position, title
            FROM anaa_official_nominees WHERE category_id = :category_id AND id = :id LIMIT 1');
        $stmt->execute([':category_id' => $categoryId, ':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function forCategory(int $categoryId): array {
        $stmt = $this->db->prepare('SELECT id, edition_id, category_id, entry_id, position, title, parent_title, image
            FROM anaa_official_nominees WHERE category_id = :category_id ORDER BY position, id');
        $stmt->execute([':category_id' => $categoryId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}