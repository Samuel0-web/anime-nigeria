<?php
declare(strict_types=1);

namespace App\Services\Anca;

/** The stored phases, in order. "Not open" is the absence of an active edition, not a phase. Pure. */
final class AncaPhase {
    public const ORDER = ['coming_soon', 'nominations', 'nomination_review', 'voting', 'results_review', 'winners', 'archived'];

    public const LABELS = [
        'coming_soon' => 'Coming soon',
        'nominations' => 'Nominations',
        'nomination_review' => 'Nomination review',
        'voting' => 'Voting',
        'results_review' => 'Results review',
        'winners' => 'Winners',
        'archived' => 'Archived',
    ];

    public static function isValid(string $phase): bool {
        return in_array($phase, self::ORDER, true);
    }

    /** The only phase a controlled transition can move to from $phase (null at the end). */
    public static function next(string $phase): ?string {
        $index = array_search($phase, self::ORDER, true);

        return $index === false ? null : (self::ORDER[$index + 1] ?? null);
    }

    public static function isReadOnly(string $phase): bool {
        return in_array($phase, ['winners', 'archived'], true);
    }
}