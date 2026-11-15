<?php
declare(strict_types=1);

namespace App\Services\Awards;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * The one place that knows the ANAA schedule. Pure: no database, no clock (callers pass $now),
 * so every rule can be tested. UTC is authoritative; any input in another timezone is converted
 * first, and a member's local timezone is for display only.
 *
 * A period is [opensAt, closesAt). Inside it, submissions are accepted on each UTC calendar day
 * from 06:00:00 up to, not including, 24:00:00. A submission's "day" is its UTC date.
 */
final class DailyWindow {
    public const OPEN_HOUR = 6;
    public const DATETIME_FORMAT = 'Y-m-d H:i:s';
    public const DAY_FORMAT = 'Y-m-d';
    private const ISO = 'Y-m-d\TH:i:s\Z';

    public static function now(): DateTimeImmutable {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    /** 'Y-m-d H:i:s' read as UTC. Impossible dates such as 2026-02-31 are rejected. */
    public static function parse(string $value): DateTimeImmutable {
        $parsed = DateTimeImmutable::createFromFormat('!' . self::DATETIME_FORMAT, $value, new DateTimeZone('UTC'));

        if ($parsed === false || $parsed->format(self::DATETIME_FORMAT) !== $value) {
            throw new InvalidArgumentException('Invalid UTC date and time.');
        }

        return $parsed;
    }

    /** 'Y-m-d' as midnight UTC. */
    public static function parseDay(string $value): DateTimeImmutable {
        $parsed = DateTimeImmutable::createFromFormat('!' . self::DAY_FORMAT, $value, new DateTimeZone('UTC'));

        if ($parsed === false || $parsed->format(self::DAY_FORMAT) !== $value) {
            throw new InvalidArgumentException('Invalid date.');
        }

        return $parsed;
    }

    /**
     * The stored instants for an admin-chosen first and last day.
     *
     * @return array{opens_at: string, closes_at: string} 'Y-m-d H:i:s' in UTC
     */
    public static function periodFromDays(string $firstDay, string $lastDay): array {
        $first = self::parseDay($firstDay);
        $last = self::parseDay($lastDay);

        if ($last < $first) {
            throw new InvalidArgumentException('The last day must not be before the first day.');
        }

        return [
            'opens_at' => $first->setTime(self::OPEN_HOUR, 0)->format(self::DATETIME_FORMAT),
            'closes_at' => $last->modify('+1 day')->format(self::DATETIME_FORMAT),
        ];
    }

    /** The UTC calendar date a submission made at $at belongs to. This is the lock key. */
    public static function dayOf(DateTimeImmutable $at): string {
        return self::utc($at)->format(self::DAY_FORMAT);
    }

    /**
     * @return array{
     *   period: 'scheduled'|'active'|'closed',
     *   accepting: bool,
     *   day: string,
     *   next_opens_at: ?string,
     *   window_closes_at: ?string
     * } Instants are ISO 8601 UTC ('...Z'). next_opens_at is the next moment submissions open
     *   (null when the period will have ended); window_closes_at is set only while accepting.
     */
    public static function state(DateTimeImmutable $opensAt, DateTimeImmutable $closesAt,
        ?DateTimeImmutable $closedEarlyAt, DateTimeImmutable $now
    ): array {
        $opensAt = self::utc($opensAt);
        $closesAt = self::utc($closesAt);
        $now = self::utc($now);
        $close = $closedEarlyAt !== null && self::utc($closedEarlyAt) < $closesAt
            ? self::utc($closedEarlyAt) : $closesAt;
        $day = $now->format(self::DAY_FORMAT);

        if ($now < $opensAt) {
            $next = $opensAt;

            if ((int) $next->format('G') < self::OPEN_HOUR) {
                $next = $next->setTime(self::OPEN_HOUR, 0);
            }

            return self::result('scheduled', false, $day, $next < $close ? $next : null, null);
        }

        if ($now >= $close) {
            return self::result('closed', false, $day, null, null);
        }

        $todayOpens = $now->setTime(self::OPEN_HOUR, 0);
        $midnight = $now->setTime(0, 0)->modify('+1 day');

        if ($now >= $todayOpens) {
            $windowCloses = $midnight < $close ? $midnight : $close;
            $next = $midnight->setTime(self::OPEN_HOUR, 0);

            return self::result('active', true, $day, $next < $close ? $next : null, $windowCloses);
        }

        return self::result('active', false, $day, $todayOpens < $close ? $todayOpens : null, null);
    }

    /** @return array<string, mixed> */
    private static function result(string $period, bool $accepting, string $day,
        ?DateTimeImmutable $nextOpensAt, ?DateTimeImmutable $windowClosesAt
    ): array {
        return [
            'period' => $period,
            'accepting' => $accepting,
            'day' => $day,
            'next_opens_at' => $nextOpensAt?->format(self::ISO),
            'window_closes_at' => $windowClosesAt?->format(self::ISO),
        ];
    }

    private static function utc(DateTimeImmutable $at): DateTimeImmutable {
        return $at->setTimezone(new DateTimeZone('UTC'));
    }
}