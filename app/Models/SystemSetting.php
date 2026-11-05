<?php
namespace App\Models;
use PDO;

class SystemSetting {
    public function __construct(private PDO $db) {}

    public function find(string $section): ?array {
        $stmt = $this->db->prepare('SELECT section, settings, secret, updated_by,
                UNIX_TIMESTAMP(updated_at) AS updated_ts
            FROM system_settings WHERE section = :section LIMIT 1');
        $stmt->execute([':section' => $section]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function save(string $section, string $settingsJson, ?string $secret, ?int $userId): void {
        $stmt = $this->db->prepare('INSERT INTO system_settings (section, settings, secret, updated_by)
            VALUES (:section, :settings, :secret, :updated_by)
            ON DUPLICATE KEY UPDATE settings = VALUES(settings), secret = VALUES(secret),
                updated_by = VALUES(updated_by)');
        $stmt->execute([
            ':section' => $section,
            ':settings' => $settingsJson,
            ':secret' => $secret,
            ':updated_by' => $userId,
        ]);
    }

    public function delete(string $section): void {
        $stmt = $this->db->prepare('DELETE FROM system_settings WHERE section = :section');
        $stmt->execute([':section' => $section]);
    }
}