<?php
namespace App\Support;

use DateTimeImmutable;

/** Derives "12m ago" / "Yesterday" from a real timestamp. Never stored. */
final class RelativeTime {
    public static function ago(int $timestamp, ?int $now = null): string {
        $now ??= time();
        $diff = max(0, $now - $timestamp);

        if ($diff < 60) {
            return 'Just now';
        }

        if ($diff < 3600) {
            return intdiv($diff, 60) . 'm ago';
        }

        if ($diff < 86400) {
            return intdiv($diff, 3600) . 'h ago';
        }

        $then = (new DateTimeImmutable())->setTimestamp($timestamp)->setTime(0, 0);
        $today = (new DateTimeImmutable())->setTimestamp($now)->setTime(0, 0);
        $days = (int) $today->diff($then)->days;

        if ($days <= 1) {
            return 'Yesterday';
        }

        if ($days < 7) {
            return $days . ' days ago';
        }

        return $then->format($then->format('Y') === $today->format('Y') ? 'M j' : 'M j, Y');
    }
}