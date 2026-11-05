<?php
namespace App\Services;

use App\Core\Logger;
use App\Database\Database;
use App\Models\BlogComment;
use App\Support\AchievementRules;

/**
 * The ONLY place feature code calls to say "something happened that may earn an achievement".
 * Every method is safe to call after the feature's own data is committed, never throws, and never
 * changes what the feature returns: a failure here is logged and swallowed. AchievementService stays
 * the authority; this class only decides WHICH slugs to ask it for.
 */
final class AchievementTriggers {
    /** After a brand-new account has finished registration (verified email + username chosen). */
    public static function afterRegistration(int $userId): void {
        try {
            if (!FoundingWindowService::make()->isEligibleUser($userId)) {
                return; // outside the window, not a finished active member, or the window is not stored yet
            }

            AchievementService::make()->award($userId, AchievementRules::foundingSlug());
        } catch (\Throwable $e) {
            Logger::error($e);
        }
    }

    /** After a comment or reply has been persisted. $user is the authenticated user row. */
    public static function afterComment(array $user): void {
        try {
            if (($user['role'] ?? null) !== 'member' || !empty($user['banned_at']) || !empty($user['deleted_at'])) {
                return;
            }

            $userId = (int) $user['id'];
            $count = (new BlogComment(Database::connection()))->countByUser($userId);
            $achievements = AchievementService::make();
            $slugs = self::missingCommentSlugs($count, static fn (string $slug): bool => $achievements->hasEarned($userId, $slug));

            foreach ($slugs as $slug) {
                try {
                    $achievements->award($userId, $slug); // lowest threshold first, so notifications arrive in order
                } catch (\Throwable $e) {
                    Logger::error($e); // one failed slug must not stop the next
                }
            }
        } catch (\Throwable $e) {
            Logger::error($e);
        }
    }

    /**
     * Pure. Every milestone the count has reached that the member does not hold yet, lowest first.
     * Because it asks for ALL reached milestones (not just the exact one), a missed award heals itself
     * on the member's next comment.
     *
     * @param callable(string):bool $hasEarned
     * @return string[]
     */
    public static function missingCommentSlugs(int $count, callable $hasEarned): array {
        return array_values(array_filter(
            AchievementRules::commentSlugsFor($count),
            static fn (string $slug): bool => !$hasEarned($slug)
        ));
    }
}