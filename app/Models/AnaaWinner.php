<?php
namespace App\Models;
use PDO;

class AnaaWinner {
    public function __construct(private PDO $db) {}

    /** Throws a PDOException (code 1062) if the category already has a winner (no joint winners exist). */
    public function insert(array $row): int {
        $this->db->prepare('INSERT INTO anaa_winners
                (edition_id, category_id, official_nominee_id, nominee_title, nominee_parent_title, nominee_image,
                 category_name, category_slug, category_accent, award_year, resolution_method, revision_id, created_by)
            VALUES (:edition_id, :category_id, :official_nominee_id, :nominee_title, :nominee_parent_title, :nominee_image,
                 :category_name, :category_slug, :category_accent, :award_year, :resolution_method, :revision_id, :created_by)')
            ->execute([
                ':edition_id' => $row['edition_id'],
                ':category_id' => $row['category_id'],
                ':official_nominee_id' => $row['official_nominee_id'],
                ':nominee_title' => $row['nominee_title'],
                ':nominee_parent_title' => $row['nominee_parent_title'],
                ':nominee_image' => $row['nominee_image'],
                ':category_name' => $row['category_name'],
                ':category_slug' => $row['category_slug'],
                ':category_accent' => $row['category_accent'],
                ':award_year' => $row['award_year'],
                ':resolution_method' => $row['resolution_method'],
                ':revision_id' => $row['revision_id'],
                ':created_by' => $row['created_by'],
            ]);

        return (int) $this->db->lastInsertId();
    }

    public function forEdition(int $editionId): array {
        $stmt = $this->db->prepare('SELECT w.id, w.category_id, w.official_nominee_id, w.nominee_title, w.nominee_parent_title,
                w.nominee_image, w.category_name, w.category_slug, w.category_accent, w.award_year, w.resolution_method,
                w.revision_id, w.created_at
            FROM anaa_winners w INNER JOIN anaa_categories c ON c.id = w.category_id
            WHERE w.edition_id = :edition_id ORDER BY c.position, c.id');
        $stmt->execute([':edition_id' => $editionId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}