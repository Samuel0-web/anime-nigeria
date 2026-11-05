<?php
namespace App\Support;

/**
 * Read-only view of the `rule` entries in database/seeders/data/achievements.php, so the thresholds
 * exist in exactly one place. Pure: no database, no cache, no side effects.
 */
final class AchievementRules {
    private static ?array $definitions = null;

    /** @return array<string,array> slug => rule */
    private static function rules(): array {
        if (self::$definitions === null) {
            $catalogue = require dirname(__DIR__, 2) . '/database/seeders/data/achievements.php';
            $rules = [];

            foreach ((array) ($catalogue['definitions'] ?? []) as $slug => $def) {
                if (isset($def['rule']) && is_array($def['rule'])) {
                    $rules[(string) $slug] = $def['rule'];
                }
            }

            self::$definitions = $rules;
        }

        return self::$definitions;
    }

    /** @return array<string,int> slug => comment threshold, lowest threshold first */
    public static function commentMilestones(): array {
        $out = [];

        foreach (self::rules() as $slug => $rule) {
            if (($rule['type'] ?? null) === 'comment_count' && (int) ($rule['threshold'] ?? 0) > 0) {
                $out[$slug] = (int) $rule['threshold'];
            }
        }

        asort($out);

        return $out;
    }

    /** Slugs whose threshold is met by $count persisted comments. */
    public static function commentSlugsFor(int $count): array {
        return array_keys(array_filter(self::commentMilestones(), static fn (int $t): bool => $count >= $t));
    }

    public static function foundingSlug(): string {
        foreach (self::rules() as $slug => $rule) {
            if (($rule['type'] ?? null) === 'founding_window') {
                return $slug;
            }
        }

        throw new \LogicException('The catalogue has no founding_window rule.');
    }

    public static function foundingWindowDays(): int {
        $days = (int) (self::rules()[self::foundingSlug()]['days'] ?? 0);

        if ($days < 1) {
            throw new \LogicException('The founding window must be at least one day.');
        }

        return $days;
    }
}