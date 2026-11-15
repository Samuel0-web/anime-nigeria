<?php
declare(strict_types=1);

namespace App\Services\Awards;

/**
 * Pure ranking of one category's candidates. Competition ranking: rank = 1 + the number of
 * candidates with strictly more nominations, so ties share a rank (1, 2, 2, 4). A candidate
 * qualifies when it has at least one nomination and its rank is within the limit, which means
 * everyone tied across the limit line advances, even if that exceeds the limit. Those candidates
 * are flagged as a cutoff tie. Nothing here can be overridden by an administrator.
 */
final class Ranking {
    /**
     * @param array<int, int> $counts candidate id => submissions
     * @return array<int, array{rank: int, qualifies: bool, cutoff_tie: bool}>
     */
    public static function rank(array $counts, int $limit): array {
        $sizes = array_count_values($counts);
        $out = [];

        foreach ($counts as $id => $count) {
            $higher = 0;

            foreach ($counts as $other) {
                if ($other > $count) {
                    $higher++;
                }
            }

            $rank = $higher + 1;
            $qualifies = $count > 0 && $rank <= $limit;
            $out[$id] = [
                'rank' => $rank,
                'qualifies' => $qualifies,
                'cutoff_tie' => $qualifies && $rank + $sizes[$count] - 1 > $limit,
            ];
        }

        return $out;
    }
}