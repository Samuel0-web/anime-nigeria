<?php
declare(strict_types=1);

namespace App\Services\Anca;

use App\Services\Awards\DailyWindow;
use DateTimeImmutable;
use DateTimeZone;

/**
 * The state of an ANCA period. Nominations are continuous from opens_at (06:00 UTC on the first day) to closes_at
 * (00:00 UTC after the last day). Voting keeps ANAA's daily 06:00 to 00:00 UTC window, so it is delegated to
 * DailyWindow. Pure: the clock is passed in. A deadline only changes this state, it never moves a phase.
 */
final class AncaWindow {
    private const ISO = 'Y-m-d\TH:i:s\Z';

    /**
     * @param array<string, mixed> $period an anca_periods row (kind, opens_at, closes_at, closed_early_at)
     * @return array{period: string, accepting: bool, day: string, next_opens_at: ?string, window_closes_at: ?string}
     */
    public static function state(array $period, DateTimeImmutable $now): array {
        $opens = DailyWindow::parse((string) $period['opens_at']);
        $closes = DailyWindow::parse((string) $period['closes_at']);
        $early = empty($period['closed_early_at']) ? null : DailyWindow::parse((string) $period['closed_early_at']);

        if (($period['kind'] ?? '') === 'voting') {
            return DailyWindow::state($opens, $closes, $early, $now);
        }

        $now = $now->setTimezone(new DateTimeZone('UTC'));
        $close = $early !== null && $early < $closes ? $early : $closes;
        $day = DailyWindow::dayOf($now);

        if ($now < $opens) {
            return self::result('scheduled', false, $day, $opens < $close ? $opens : null, null);
        }

        if ($now >= $close) {
            return self::result('closed', false, $day, null, null);
        }

        return self::result('active', true, $day, null, $close);
    }

    private static function result(string $period, bool $accepting, string $day, ?DateTimeImmutable $next,
        ?DateTimeImmutable $closes
    ): array {
        return [
            'period' => $period,
            'accepting' => $accepting,
            'day' => $day,
            'next_opens_at' => $next?->format(self::ISO),
            'window_closes_at' => $closes?->format(self::ISO),
        ];
    }
}