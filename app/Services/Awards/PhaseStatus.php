<?php
declare(strict_types=1);

namespace App\Services\Awards;

use DateTimeImmutable;

/**
 * Derives the intermediate status the frontend needs from the stored phase, the phase's period and
 * the clock. Pure: nothing here is stored, and nothing here ever advances a phase. A deadline only
 * changes the status; a person has to move the edition on.
 *
 *   coming_soon                       scheduled
 *   nominations / voting, not open    scheduled
 *   nominations / voting, open        active
 *   closed, review not confirmed      awaiting_review
 *   closed, review confirmed          ready_for_transition
 *   winners                           published
 *   archived                          archived
 */
final class PhaseStatus {
    public const STATUSES = ['scheduled', 'active', 'awaiting_review', 'ready_for_transition', 'published', 'archived'];

    /**
     * @param array{opens_at: string, closes_at: string, closed_early_at?: ?string, review_confirmed_at?: ?string}|null $window
     * @return array{status: string, window: ?array<string, mixed>} window is DailyWindow::state() or null
     */
    public static function derive(string $phase, ?array $window, DateTimeImmutable $now): array {
        if ($phase === 'winners') {
            return ['status' => 'published', 'window' => null];
        }

        if ($phase === 'archived') {
            return ['status' => 'archived', 'window' => null];
        }

        if ($phase === 'coming_soon' || $window === null) {
            return ['status' => 'scheduled', 'window' => null];
        }

        $state = DailyWindow::state(
            DailyWindow::parse($window['opens_at']),
            DailyWindow::parse($window['closes_at']),
            empty($window['closed_early_at']) ? null : DailyWindow::parse($window['closed_early_at']),
            $now
        );

        $status = match ($state['period']) {
            'scheduled' => 'scheduled',
            'active' => 'active',
            default => empty($window['review_confirmed_at']) ? 'awaiting_review' : 'ready_for_transition',
        };

        return ['status' => $status, 'window' => $state];
    }

    /**
     * DailyWindow::state() for any period row (a phase window or a runoff): opens_at, closes_at, closed_early_at.
     *
     * @param array<string, mixed> $window
     * @return array<string, mixed>
     */
    public static function windowState(array $window, DateTimeImmutable $now): array {
        return DailyWindow::state(
            DailyWindow::parse((string) $window['opens_at']),
            DailyWindow::parse((string) $window['closes_at']),
            empty($window['closed_early_at']) ? null : DailyWindow::parse((string) $window['closed_early_at']),
            $now
        );
    }
}