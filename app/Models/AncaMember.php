<?php
namespace App\Models;

use PDO;

/** The one definition of who can be nominated. */
class AncaMember {
    private const COLUMNS = 'u.id, u.fullname, u.username, u.avatar';
    private const SUGGESTED = 12;
    private const RESULTS = 15;

    public function __construct(private PDO $db) {}

    private function where(string $eligibility): string {
        $rule = match ($eligibility) {
            'all_members' => '',
            'staff' => " AND u.role IN ('admin', 'moderator')",
            default => ' AND 1 = 0', // an unknown rule matches nobody
        };

        return " FROM users u WHERE u.deleted_at IS NULL AND u.banned_at IS NULL
            AND (u.suspended_until IS NULL OR u.suspended_until <= :now)
            AND u.email_verified_at IS NOT NULL AND u.last_login_at IS NOT NULL
            AND u.username IS NOT NULL AND u.username <> '' AND u.id <> :viewer" . $rule;
    }

    /** The same seed always gives the same selection, so reloading cannot reroll it. */
    public function suggested(string $eligibility, int $viewerId, string $now, string $seed): array {
        $stmt = $this->db->prepare('SELECT ' . self::COLUMNS . $this->where($eligibility)
            . ' ORDER BY SHA2(CONCAT(:seed, u.id), 256) LIMIT ' . self::SUGGESTED);
        $stmt->execute([':now' => $now, ':viewer' => $viewerId, ':seed' => $seed]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function search(string $eligibility, int $viewerId, string $now, string $query): array {
        $like = addcslashes($query, '\\%_');
        $stmt = $this->db->prepare('SELECT ' . self::COLUMNS . $this->where($eligibility)
            . ' AND (u.username LIKE :username OR u.fullname LIKE :fullname)
            ORDER BY (u.username LIKE :prefix) DESC, u.username ASC LIMIT ' . self::RESULTS);
        $stmt->execute([
            ':now' => $now,
            ':viewer' => $viewerId,
            ':username' => "%{$like}%",
            ':fullname' => "%{$like}%",
            ':prefix' => "{$like}%",
        ]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Re-check at submission time, against the current role and account state. */
    public function findEligible(int $userId, string $eligibility, int $viewerId, string $now): ?array {
        $stmt = $this->db->prepare('SELECT ' . self::COLUMNS . $this->where($eligibility)
            . ' AND u.id = :id LIMIT 1 LOCK IN SHARE MODE');
        $stmt->execute([':now' => $now, ':viewer' => $viewerId, ':id' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }
}