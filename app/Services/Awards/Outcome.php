<?php
declare(strict_types=1);

namespace App\Services\Awards;

/** Pure: decides a category's outcome from its tallies. No joint winners exist, so a tie is never an outcome. */
final class Outcome {
    /**
     * @param array<int, int> $votes nominee id => votes
     * @return list<int> every nominee tied for the most votes (all of them when nobody has any)
     */
    public static function leaders(array $votes): array {
        if ($votes === []) {
            return [];
        }

        $max = max($votes);

        return array_keys(array_filter($votes, static fn (int $count): bool => $count === $max));
    }

    /**
     * winner (one original leader), tie (tied for first, including zero votes), runoff_pending,
     * runoff_winner or runoff_tie. A runoff that is kept decides the category even if a ban has since
     * given the original vote a single leader; a voided runoff falls back to the original vote.
     *
     * @param list<int> $originalLeaders
     * @param array{closed: bool, leaders: list<int>, voided: bool}|null $runoff
     * @return array{outcome: string, leader: ?int}
     */
    public static function decide(array $originalLeaders, ?array $runoff): array {
        if ($runoff !== null && !$runoff['voided']) {
            if (!$runoff['closed']) {
                return ['outcome' => 'runoff_pending', 'leader' => null];
            }

            return count($runoff['leaders']) === 1
                ? ['outcome' => 'runoff_winner', 'leader' => $runoff['leaders'][0]]
                : ['outcome' => 'runoff_tie', 'leader' => null];
        }

        return count($originalLeaders) === 1
            ? ['outcome' => 'winner', 'leader' => $originalLeaders[0]]
            : ['outcome' => 'tie', 'leader' => null];
    }
}