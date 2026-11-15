<?php
declare(strict_types=1);

namespace App\Services\Awards;

use DateTimeImmutable;

/**
 * The rules every member submission (nominations now, votes in Stage 4) must pass. Pure: the clock
 * is passed in, so every rule can be tested.
 */
final class Participation {
    private const MESSAGES = [
        'nominations' => [
            'not_open' => 'Nominations are not open.',
            'scheduled' => 'Nominations have not opened yet.',
            'closed' => 'Nominations have closed.',
            'between' => 'Nominations reopen every day at 06:00 UTC.',
        ],
        'voting' => [
            'not_open' => 'Voting is not open.',
            'scheduled' => 'Voting has not opened yet.',
            'closed' => 'Voting has closed.',
            'between' => 'Voting reopens every day at 06:00 UTC.',
        ],
    ];

    /** A banned, removed or currently suspended account cannot take part. */
    public static function assertMember(array $user, DateTimeImmutable $now): void {
        $blocked = empty($user['id']) || !empty($user['banned_at']) || !empty($user['deleted_at']);

        if (!$blocked && !empty($user['suspended_until'])) {
            $until = strtotime((string) $user['suspended_until'] . ' UTC');
            $blocked = $until !== false && $until > $now->getTimestamp();
        }

        if ($blocked) {
            throw new AwardsException('Your account cannot take part in the awards.', 403);
        }
    }

    /**
     * The edition must be in $phase with a period that is accepting submissions right now.
     *
     * @param array<string, mixed>|null $window the phase's anaa_phase_windows row
     * @return array<string, mixed> DailyWindow::state() for the period
     */
    public static function assertOpen(array $edition, ?array $window, string $phase, DateTimeImmutable $now): array {
        $text = self::MESSAGES[$phase] ?? self::MESSAGES['nominations'];

        if ($edition['phase'] !== $phase || $window === null) {
            throw new AwardsException($text['not_open'], 409);
        }

        $state = DailyWindow::state(
            DailyWindow::parse((string) $window['opens_at']),
            DailyWindow::parse((string) $window['closes_at']),
            empty($window['closed_early_at']) ? null : DailyWindow::parse((string) $window['closed_early_at']),
            $now
        );

        if ($state['accepting']) {
            return $state;
        }

        $reason = match ($state['period']) {
            'scheduled' => 'scheduled',
            'closed' => 'closed',
            default => 'between',
        };

        throw new AwardsException($text[$reason], 409, [], [
            'period' => $state['period'],
            'next_opens_at' => $state['next_opens_at'],
        ]);
    }
}