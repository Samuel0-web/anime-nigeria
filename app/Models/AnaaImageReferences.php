<?php
namespace App\Models;
use PDO;

/** Answers one question: does anything in the awards tables still point at this image file? */
class AnaaImageReferences {
    private const PLACES = [
        'anaa_official_nominees' => 'image',
        'anaa_winners' => 'nominee_image',
        'anaa_entries' => 'image',
        'anaa_categories' => 'image',
        'anaa_editions' => 'hero_image',
    ];

    public function __construct(private PDO $db) {}

    public function exists(string $path): bool {
        foreach (self::PLACES as $table => $column) {
            $stmt = $this->db->prepare("SELECT 1 FROM {$table} WHERE {$column} = :path LIMIT 1");
            $stmt->execute([':path' => $path]);

            if ($stmt->fetchColumn() !== false) {
                return true;
            }
        }

        return false;
    }
}