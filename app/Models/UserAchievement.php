<?php
namespace App\Models;
use PDO;
use PDOException;

class UserAchievement {
    private const UNIQUE_KEY = 'uq_user_achievements_user_achievement';

    public function __construct(private PDO $db) {}

    /**
     * Plain INSERT (no IGNORE / ON DUPLICATE). A duplicate pair throws a PDOException
     * (see isDuplicate()); every other failure also throws, so nothing is hidden.
     */
    public function insert(int $userId, int $achievementId, string $earnedAtUtc): void {
        $stmt = $this->db->prepare('INSERT INTO user_achievements (user_id, achievement_id, earned_at)
            VALUES (:user_id, :achievement_id, :earned_at)');
        $stmt->execute([
            ':user_id'        => $userId,
            ':achievement_id' => $achievementId,
            ':earned_at'      => $earnedAtUtc,
        ]);

        if ($stmt->rowCount() !== 1) {
            throw new \RuntimeException('Achievement award INSERT did not affect exactly one row.');
        }
    }

    /** MySQL/MariaDB error 1062 on THIS table's unique key (a foreign-key error is 1451/1452, never 1062). */
    public static function isDuplicate(PDOException $e): bool {
        return (int) ($e->errorInfo[1] ?? 0) === 1062 && str_contains($e->getMessage(), self::UNIQUE_KEY);
    }

    public function earnedTimestamp(int $userId, int $achievementId): ?int {
        $stmt = $this->db->prepare('SELECT UNIX_TIMESTAMP(earned_at) FROM user_achievements
            WHERE user_id = :user_id AND achievement_id = :achievement_id');
        $stmt->execute([':user_id' => $userId, ':achievement_id' => $achievementId]);
        $value = $stmt->fetchColumn();

        return $value === false ? null : (int) $value;
    }

    /** @return list<array{slug:string, earned_ts:int}> Newest first. UNIX_TIMESTAMP keeps this tz-safe. */
    public function earnedByUser(int $userId): array {
        $stmt = $this->db->prepare('SELECT a.slug AS slug, UNIX_TIMESTAMP(ua.earned_at) AS earned_ts
            FROM user_achievements ua JOIN achievements a ON a.id = ua.achievement_id
            WHERE ua.user_id = :user_id ORDER BY ua.earned_at DESC, ua.id DESC');
        $stmt->execute([':user_id' => $userId]);

        return array_map(
            static fn (array $r): array => ['slug' => (string) $r['slug'], 'earned_ts' => (int) $r['earned_ts']],
            $stmt->fetchAll(PDO::FETCH_ASSOC)
        );
    }

    /** Minimal user facts needed to decide award and notification eligibility (never loads the password hash). */
    public function recipient(int $userId): ?array {
        $stmt = $this->db->prepare('SELECT id, role, banned_at, deleted_at FROM users WHERE id = :id');
        $stmt->execute([':id' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }
}