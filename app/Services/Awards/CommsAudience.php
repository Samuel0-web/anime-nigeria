<?php
declare(strict_types=1);

namespace App\Services\Awards;

use App\Models\AnaaVote;
use DateTimeImmutable;
use PDO;

/**
 * Who a communication is for. A participant is an account that can take part in the awards (not banned, not
 * deleted, not currently suspended: the same rules as Participation::assertMember), whatever its role, because
 * staff can vote too. Each recipient carries the channels that apply: email needs a verified address, and the
 * in-app notification only exists for the member role (the anime_award type is members-only).
 */
final class CommsAudience {
    public function __construct(private PDO $db) {}

    /** @return list<array{user_id: int, email: bool, in_app: bool}> */
    public function participants(DateTimeImmutable $now): array {
        $stmt = $this->db->prepare('SELECT id, role, email_verified_at FROM users
            WHERE banned_at IS NULL AND deleted_at IS NULL AND (suspended_until IS NULL OR suspended_until <= :now)
            ORDER BY id');
        $stmt->execute([':now' => $now->format(DailyWindow::DATETIME_FORMAT)]);
        $out = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[] = [
                'user_id' => (int) $row['id'],
                'email' => $row['email_verified_at'] !== null,
                'in_app' => (string) $row['role'] === 'member',
            ];
        }

        return $out;
    }

    /**
     * The participants a runoff message goes to: everyone when any of the runoffs is open to all members,
     * otherwise only those who voted in one of the tied categories in the original vote.
     *
     * @param list<array<string, mixed>> $runoffs anaa_runoffs rows (edition_id, category_id, voter_scope)
     * @return list<array{user_id: int, email: bool, in_app: bool}>
     */
    public function runoffVoters(array $runoffs, DateTimeImmutable $now): array {
        if ($runoffs === []) {
            return [];
        }

        $everyone = array_filter($runoffs, static fn (array $r): bool => ($r['voter_scope'] ?? 'all_members') !== 'original_voters') !== [];
        $all = $this->participants($now);

        if ($everyone) {
            return $all;
        }

        $categoryIds = array_values(array_unique(array_map(static fn (array $r): int => (int) $r['category_id'], $runoffs)));
        $marks = implode(',', array_fill(0, count($categoryIds), '?'));
        $stmt = $this->db->prepare("SELECT DISTINCT user_id FROM anaa_votes WHERE edition_id = ? AND category_id IN ({$marks})");
        $stmt->execute([(int) $runoffs[0]['edition_id'], ...$categoryIds]);
        $voters = array_fill_keys(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)), true);

        return array_values(array_filter($all, static fn (array $p): bool => isset($voters[$p['user_id']])));
    }

    /**
     * The runoffs among $runoffs this member can vote in (used when the message is written, so a member of an
     * original_voters runoff is only told about the categories they voted in).
     *
     * @param list<array<string, mixed>> $runoffs
     * @return list<array<string, mixed>>
     */
    public function runoffsFor(array $runoffs, int $userId): array {
        $votes = new AnaaVote($this->db);

        return array_values(array_filter($runoffs, static fn (array $r): bool
            => ($r['voter_scope'] ?? 'all_members') !== 'original_voters'
                || $votes->hasVoted((int) $r['edition_id'], (int) $r['category_id'], $userId)));
    }
}