<?php
namespace App\Models;
use PDO;

class AnaaProtectionEvent {
    public const EVENTS = ['triggers_installed', 'triggers_skipped'];

    public function __construct(private PDO $db) {}

    public function record(string $event, ?string $reason = null, ?string $dbError = null, ?string $detail = null): void {
        if (!in_array($event, self::EVENTS, true)) {
            throw new \InvalidArgumentException('Unknown protection event.');
        }

        $this->db->prepare('INSERT INTO anaa_protection_events (event, reason, db_error, detail)
            VALUES (:event, :reason, :db_error, :detail)')
            ->execute([
                ':event' => $event,
                ':reason' => $reason === null ? null : mb_substr($reason, 0, 500),
                ':db_error' => $dbError === null ? null : mb_substr($dbError, 0, 500),
                ':detail' => $detail === null ? null : mb_substr($detail, 0, 500),
            ]);
    }

    public function latest(): ?array {
        $row = $this->db->query('SELECT id, event, reason, db_error, detail, created_at
            FROM anaa_protection_events ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** @return list<array<string, mixed>> newest first */
    public function recent(int $limit = 20): array {
        $stmt = $this->db->prepare('SELECT id, event, reason, db_error, detail, created_at
            FROM anaa_protection_events ORDER BY id DESC LIMIT :limit');
        $stmt->bindValue(':limit', max(1, min(200, $limit)), PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}