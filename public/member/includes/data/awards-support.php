<?php
declare(strict_types=1);

/**
 * Pure presentation helpers for the member Anime Awards pages. No I/O, no state. Safe to require_once from any
 * Awards partial. The data comes from MemberAwardsService (via awards-view.php); these only format it.
 */

if (!function_exists('akd_award_phase_order')) {
    /**
     * @return list<string>
     */
    function akd_award_phase_order(): array {
        return ['nominations', 'voting', 'winners'];
    }
}

if (!function_exists('akd_award_format_date')) {
    /**
     * Format a Y-m-d date string for display. Falls back to the raw string if it can't be parsed.
     */
    function akd_award_format_date(string $date): string {
        $timestamp = strtotime($date);
        return $timestamp ? date('F j, Y', $timestamp) : $date;
    }
}

if (!function_exists('akd_award_text')) {
    /** Replaces {year} in a piece of wording with the edition's real year. */
    function akd_award_text(?string $text, ?int $year): string {
        return $year === null ? (string) $text : str_replace('{year}', (string) $year, (string) $text);
    }
}

if (!function_exists('akd_award_plural')) {
    function akd_award_plural(int $count, string $one, ?string $many = null): string {
        return $count . ' ' . ($count === 1 ? $one : ($many ?? $one . 's'));
    }
}

if (!function_exists('akd_award_timeline_state_for')) {
    /**
     * Timeline state for a step, from the real phase and status.
     *
     * @param string|null $phase  coming_soon, nominations, voting or winners (null: no edition)
     * @param string|null $status scheduled, active, awaiting_review, ready_for_transition, published
     * @return string One of: closed, open, available, upcoming.
     */
    function akd_award_timeline_state_for(string $stepKey, ?string $phase, ?string $status): string {
        if ($phase === null || $phase === 'coming_soon') {
            return 'upcoming';
        }

        $order = akd_award_phase_order();
        $stepIndex = array_search($stepKey, $order, true);
        $currentIndex = array_search($phase, $order, true);

        if ($stepIndex === false || $currentIndex === false || $stepIndex > $currentIndex) {
            return 'upcoming';
        }

        if ($stepIndex < $currentIndex) {
            return 'closed';
        }

        if ($stepKey === 'winners') {
            return 'available';
        }

        // The current step: open only while it is really accepting, closed once its period has ended.
        return match ($status) {
            'active' => 'open',
            'scheduled' => 'upcoming',
            default => 'closed',
        };
    }
}

if (!function_exists('akd_award_archive_view')) {
    /**
     * Shapes one archived edition (a MemberAwardsService history item) for the Winners page partials: the
     * featured winner card and the grid of the other category winners. The featured category is the one the
     * service already picked from the snapshot; if it is somehow missing, the first category is used.
     *
     * @param array<string, mixed> $edition
     * @return array{featured: array<string, mixed>|null, others: list<array<string, mixed>>}
     */
    function akd_award_archive_view(array $edition): array {
        $cards = [];

        foreach ($edition['categories'] ?? [] as $category) {
            $winner = $category['nominees'][0] ?? null; // the snapshot lists the winner first

            if ($winner === null) {
                continue;
            }

            $cards[] = [
                'slug' => $category['slug'],
                'name' => $category['name'],
                'accent' => $category['accent'],
                'winner' => ['image' => $winner['image'], 'title' => $winner['title'], 'subtitle' => $winner['subtitle']],
            ];
        }

        $featured = null;

        foreach ($cards as $card) {
            if ($card['slug'] === ($edition['featured'] ?? null)) {
                $featured = $card;
                break;
            }
        }

        $featured ??= $cards[0] ?? null;
        $others = array_values(array_filter(
            $cards,
            static fn (array $card): bool => $featured === null || $card['slug'] !== $featured['slug']
        ));

        return ['featured' => $featured, 'others' => $others];
    }
}