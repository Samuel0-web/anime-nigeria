<?php
declare(strict_types=1);

namespace App\Services\Awards;

use DateTimeImmutable;

/**
 * Decides which communications are due, from the edition, its periods, its runoffs, the periodic state, the
 * dispatch keys already in the ledger and the clock. Pure: it reads nothing, writes nothing, and never looks
 * at the clock (the caller passes $now), so every rule is testable. It never advances a phase. Only the active
 * edition is planned.
 *
 * Each intent is one message:
 *   kind         what it is (see MEMBER_KINDS and STAFF_KINDS)
 *   key          the idempotency key, unique per edition. Anything already in $existing is dropped.
 *   audience     'members' (email and in-app) or 'staff' (in-app only)
 *   due_at       the moment it became due, UTC 'Y-m-d H:i:s'
 *   stream       'nominations' or 'voting' when it counts as a message of that stream, else null
 *   payload      extra facts, for example the runoff ids it covers
 *   skip_reason  null to send it; otherwise it is recorded as skipped for that reason and never sent
 *   periodic_slot  the periodic slot it consumes, or null
 *
 * Rules, in short:
 *  - a period-open message goes out once the edition is in that phase and the period is open; if that moment
 *    was missed (the period already closed, or the phase moved on) it is recorded as skipped
 *  - a closing-soon message goes out reminder_lead_hours before the period closes; skipped when the period is
 *    shorter than that (the open message already covers it). Extending a period moves its close, so it earns a
 *    new reminder before the new close
 *  - a periodic reminder goes out every periodic_email_days from the period's opening, only while it is open
 *    (never in review), and is skipped when it falls in the closing-soon window, within 24 hours of another
 *    message of the same stream, or more than 24 hours late. Runoffs have no periodic reminders
 *  - runoff messages are grouped by the start (open) or the close (closing-soon) they share, leave out voided
 *    runoffs, and carry the runoff ids; the audience is decided when they are queued
 *  - staff heads-ups: a period closed and not yet reviewed, and every live runoff closed
 *  - winners published goes out once; later than 24 hours after publication it is skipped as stale
 */
final class CommsPlanner {
    /** A message later than this after it was due is skipped as stale instead of being sent late. */
    public const STALE_HOURS = 24;
    /** A periodic reminder is skipped when another message of its stream went out this recently. */
    public const RECENT_HOURS = 24;

    public const MEMBER_KINDS = ['nominations_open', 'nominations_closing', 'periodic_nominations', 'voting_open',
        'voting_closing', 'periodic_voting', 'runoff_open', 'runoff_closing', 'winners_published'];
    public const STAFF_KINDS = ['review_nominations', 'review_voting', 'runoffs_closed'];

    private const ORDER = ['coming_soon' => 0, 'nominations' => 1, 'voting' => 2, 'winners' => 3, 'archived' => 4];
    private const STREAMS = ['nominations' => 1, 'voting' => 2];

    /**
     * @param array<string, mixed> $edition the anaa_editions row
     * @param array<string, array<string, mixed>> $windows keyed 'nominations' and 'voting'
     * @param array<int, array<string, mixed>> $runoffs category id => runoff row
     * @param array<string, array{last_message_at?: ?string, last_periodic_slot?: int}> $state keyed by stream
     * @param array<string, true> $existing dispatch keys already in the ledger for this edition
     * @return list<array{kind: string, key: string, audience: string, due_at: string, stream: ?string, payload: array<string, mixed>, skip_reason: ?string, periodic_slot: ?int}>
     */
    public static function plan(array $edition, array $windows, array $runoffs, array $state, array $existing,
        DateTimeImmutable $now
    ): array {
        $phase = (string) ($edition['phase'] ?? '');

        if ((int) ($edition['is_active'] ?? 0) !== 1 || !isset(self::ORDER[$phase]) || $phase === 'archived') {
            return [];
        }

        $lead = max(1, (int) ($edition['reminder_lead_hours'] ?? 48));
        $days = max(1, (int) ($edition['periodic_email_days'] ?? 5));
        $intents = [];

        foreach (self::STREAMS as $stream => $index) {
            if (isset($windows[$stream])) {
                array_push($intents, ...self::stream($stream, $index, self::ORDER[$phase], $windows[$stream],
                    $state[$stream] ?? [], $lead, $days, $now));
            }
        }

        if ($phase === 'voting') {
            array_push($intents, ...self::runoffs($runoffs, $lead, $now));
        }

        if ($phase === 'winners' && !empty($edition['winners_published_at'])) {
            $at = DailyWindow::parse((string) $edition['winners_published_at']);
            $stale = $now->getTimestamp() - $at->getTimestamp() > self::STALE_HOURS * 3600;
            $intents[] = self::intent('winners_published', 'winners_published', 'members', $at, null, [],
                $stale ? 'stale' : null);
        }

        $intents = array_values(array_filter($intents, static fn (array $i): bool => !isset($existing[$i['key']])));
        usort($intents, static fn (array $a, array $b): int => [$a['due_at'], $a['key']] <=> [$b['due_at'], $b['key']]);

        return $intents;
    }

    // =========================================================================
    // One period: nominations or voting
    // =========================================================================
    /**
     * @param array<string, mixed> $window
     * @param array{last_message_at?: ?string, last_periodic_slot?: int} $state
     * @return list<array<string, mixed>>
     */
    private static function stream(string $stream, int $streamIndex, int $phaseIndex, array $window, array $state,
        int $lead, int $days, DateTimeImmutable $now
    ): array {
        if ($phaseIndex < $streamIndex) {
            return []; // the edition has not reached this phase yet
        }

        $opens = DailyWindow::parse((string) $window['opens_at']);
        $closes = DailyWindow::parse((string) $window['closes_at']);
        $openKey = "{$stream}_open";

        if ($phaseIndex > $streamIndex) {
            return [self::intent($openKey, $openKey, 'members', $opens, $stream, [], 'phase_passed')];
        }

        $period = PhaseStatus::windowState($window, $now)['period'];

        if ($period === 'scheduled') {
            return []; // the phase has started but the period has not opened yet: wait for it
        }

        if ($period === 'closed') {
            $out = [self::intent($openKey, $openKey, 'members', $opens, $stream, [], 'window_closed')];

            if (empty($window['review_confirmed_at'])) {
                $closedAt = empty($window['closed_early_at']) ? $closes : DailyWindow::parse((string) $window['closed_early_at']);
                $out[] = self::intent("review_{$stream}", "review_{$stream}", 'staff', $closedAt, null, []);
            }

            return $out;
        }

        // The period is open.
        $out = [self::intent($openKey, $openKey, 'members', $opens, $stream, [])];
        $closingDue = $closes->modify("-{$lead} hours");
        $closingKey = "{$stream}_closing:" . $closes->format('Ymd');
        $closingApplies = $closingDue > $opens; // a period shorter than the lead is covered by its open message

        if (!$closingApplies) {
            $out[] = self::intent("{$stream}_closing", $closingKey, 'members', $closingDue, $stream, [], 'short_period');
        } elseif ($now >= $closingDue) {
            $out[] = self::intent("{$stream}_closing", $closingKey, 'members', $closingDue, $stream, []);
        }

        $slot = intdiv($now->getTimestamp() - $opens->getTimestamp(), $days * 86400);

        if ($now > $opens && $slot >= 1 && $slot > (int) ($state['last_periodic_slot'] ?? 0)) {
            $due = $opens->modify('+' . ($slot * $days) . ' days');
            $skip = null;

            if ($closingApplies && $now >= $closingDue) {
                $skip = 'closing_soon';
            } elseif (self::recent($state['last_message_at'] ?? null, $now)) {
                $skip = 'recent_message';
            } elseif ($now->getTimestamp() - $due->getTimestamp() > self::STALE_HOURS * 3600) {
                $skip = 'stale';
            }

            $out[] = self::intent("periodic_{$stream}", "periodic:{$stream}:{$slot}", 'members', $due, $stream, [], $skip, $slot);
        }

        return $out;
    }

    // =========================================================================
    // Runoffs (only while the edition is in voting)
    // =========================================================================
    /**
     * @param array<int, array<string, mixed>> $runoffs
     * @return list<array<string, mixed>>
     */
    private static function runoffs(array $runoffs, int $lead, DateTimeImmutable $now): array {
        $live = [];
        $lastClose = null;

        foreach ($runoffs as $runoff) {
            $effective = DailyWindow::parse((string) ($runoff['closed_early_at'] ?: $runoff['closes_at']))->getTimestamp();
            $lastClose = max($lastClose ?? $effective, $effective);

            if (($runoff['review_decision'] ?? null) !== 'voided') {
                $live[] = $runoff + ['_period' => PhaseStatus::windowState($runoff, $now)['period']];
            }
        }

        if ($live === []) {
            return [];
        }

        $out = [];
        $byOpen = [];
        $byClose = [];

        foreach ($live as $runoff) {
            $byOpen[(string) $runoff['opens_at']][] = $runoff;

            if ($runoff['_period'] === 'active') {
                $byClose[(string) $runoff['closes_at']][] = $runoff;
            }
        }

        foreach ($byOpen as $opensAt => $group) {
            $opens = DailyWindow::parse((string) $opensAt);
            $key = 'runoff_open:' . $opens->format('YmdHis');
            $active = self::ids($group, 'active');

            if ($active !== []) {
                $out[] = self::intent('runoff_open', $key, 'members', $opens, null, ['runoff_ids' => $active]);
            } elseif (self::ids($group, 'scheduled') === []) {
                $out[] = self::intent('runoff_open', $key, 'members', $opens, null, ['runoff_ids' => self::ids($group)], 'window_closed');
            }
        }

        foreach ($byClose as $closesAt => $group) {
            $closes = DailyWindow::parse((string) $closesAt);
            $due = $closes->modify("-{$lead} hours");
            $firstOpen = min(array_map(static fn (array $r): int => DailyWindow::parse((string) $r['opens_at'])->getTimestamp(), $group));
            $key = 'runoff_closing:' . $closes->format('YmdHis');
            $payload = ['runoff_ids' => self::ids($group)];

            if ($due->getTimestamp() <= $firstOpen) {
                $out[] = self::intent('runoff_closing', $key, 'members', $due, null, $payload, 'short_period');
            } elseif ($now >= $due) {
                $out[] = self::intent('runoff_closing', $key, 'members', $due, null, $payload);
            }
        }

        if (array_filter($live, static fn (array $r): bool => $r['_period'] !== 'closed') === [] && $lastClose !== null) {
            $out[] = self::intent('runoffs_closed', 'runoffs_closed:' . gmdate('YmdHis', $lastClose), 'staff',
                new DateTimeImmutable('@' . $lastClose), null, ['runoff_ids' => self::ids($live)]);
        }

        return $out;
    }

    // =========================================================================
    // Internals
    // =========================================================================
    /**
     * @param list<array<string, mixed>> $group runoff rows carrying '_period'
     * @return list<int>
     */
    private static function ids(array $group, ?string $period = null): array {
        $ids = [];

        foreach ($group as $runoff) {
            if ($period === null || $runoff['_period'] === $period) {
                $ids[] = (int) $runoff['id'];
            }
        }

        sort($ids);

        return $ids;
    }

    private static function recent(?string $at, DateTimeImmutable $now): bool {
        if ($at === null || $at === '') {
            return false;
        }

        $age = $now->getTimestamp() - DailyWindow::parse($at)->getTimestamp();

        return $age >= 0 && $age < self::RECENT_HOURS * 3600;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{kind: string, key: string, audience: string, due_at: string, stream: ?string, payload: array<string, mixed>, skip_reason: ?string, periodic_slot: ?int}
     */
    private static function intent(string $kind, string $key, string $audience, DateTimeImmutable $due,
        ?string $stream, array $payload, ?string $skip = null, ?int $slot = null
    ): array {
        return [
            'kind' => $kind,
            'key' => $key,
            'audience' => $audience,
            'due_at' => $due->format(DailyWindow::DATETIME_FORMAT),
            'stream' => $stream,
            'payload' => $payload,
            'skip_reason' => $skip,
            'periodic_slot' => $slot,
        ];
    }
}