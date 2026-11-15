<?php
declare(strict_types=1);

namespace App\Services\Awards;

use App\Database\Database;
use PDO;

/**
 * Which member accounts must NOT be permanently purged right now. Purging an account sets user_id to
 * NULL on its votes (totals survive), but COUNT(DISTINCT user_id) would then drop. To keep distinct-voter
 * figures accurate, any account that voted (original or runoff) in a running edition is kept until winners
 * are published. Nominations do not protect an account. Normal purging resumes automatically once the
 * edition is in winners or archived.
 */
final class AccountRetention {
    private const CHUNK = 300;

    /**
     * @param list<int|string> $userIds
     * @return list<int> the subset that must be kept
     */
    public static function protectedAmong(array $userIds, ?PDO $db = null): array {
        $ids = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn (int $id): bool => $id > 0)));

        if ($ids === []) {
            return [];
        }

        $db ??= Database::connection();
        $kept = [];

        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $running = "e.phase IN ('coming_soon', 'nominations', 'voting')";
            $stmt = $db->prepare(
                "SELECT v.user_id FROM anaa_votes v INNER JOIN anaa_editions e ON e.id = v.edition_id
                    WHERE {$running} AND v.user_id IN ({$marks})
                UNION
                SELECT rv.user_id FROM anaa_runoff_votes rv INNER JOIN anaa_editions e ON e.id = rv.edition_id
                    WHERE {$running} AND rv.user_id IN ({$marks})"
            );
            $stmt->execute([...$chunk, ...$chunk]);

            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
                $kept[(int) $id] = (int) $id;
            }
        }

        return array_values($kept);
    }

    public static function isProtected(int $userId, ?PDO $db = null): bool {
        return self::protectedAmong([$userId], $db) !== [];
    }
}