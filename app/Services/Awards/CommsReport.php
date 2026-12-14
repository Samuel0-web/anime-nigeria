<?php
declare(strict_types=1);

namespace App\Services\Awards;

use App\Database\Database;
use App\Models\AnaaCommState;
use App\Models\AnaaDispatch;
use App\Models\AnaaEdition;
use App\Models\AnaaOutbox;
use App\Models\AnaaPhaseWindow;
use App\Models\AnaaRunoff;
use App\Services\SystemConfigService;
use DateTimeImmutable;

/**
 * The read-only picture behind the Overview's Communications tab: what the dispatcher has done for the active
 * edition (every message, with sent / skipped / failed / waiting counts per channel), the email budget, and what
 * is scheduled next. It only reads. Nothing here sends anything.
 */
final class CommsReport {
    public const HISTORY_LIMIT = 50;
    public const UPCOMING_LIMIT = 25;
    public const HORIZON_DAYS = 90;

    private const ISO = 'Y-m-d\TH:i:s\Z';
    private const KIND_LABELS = [
        'nominations_open' => 'Nominations open', 'nominations_closing' => 'Nominations closing soon',
        'periodic_nominations' => 'Nominations reminder', 'voting_open' => 'Voting open',
        'voting_closing' => 'Voting closing soon', 'periodic_voting' => 'Voting reminder',
        'runoff_open' => 'Runoff open', 'runoff_closing' => 'Runoff closing soon', 'winners_published' => 'Winners published',
        'review_nominations' => 'Staff: nominations need review', 'review_voting' => 'Staff: results need review',
        'runoffs_closed' => 'Staff: all runoffs closed',
    ];

    private static ?self $instance = null;

    public function __construct(private AnaaEdition $editions, private AnaaPhaseWindow $windows, private AnaaRunoff $runoffs,
        private AnaaDispatch $dispatches, private AnaaOutbox $outbox, private AnaaCommState $state
    ) {}

    public static function make(): self {
        $db = Database::connection();

        return self::$instance ??= new self(new AnaaEdition($db), new AnaaPhaseWindow($db), new AnaaRunoff($db),
            new AnaaDispatch($db), new AnaaOutbox($db), new AnaaCommState($db));
    }

    public function view(array $user, ?DateTimeImmutable $now = null): array {
        return Result::run(function () use ($user, $now): array {
            Guard::staff($user);
            $now ??= DailyWindow::now();
            $at = $now->format(DailyWindow::DATETIME_FORMAT);
            $limitView = SystemConfigService::make()->mailLimitsView();
            $limits = [
                'daily' => (int) $limitView['daily'],
                'reserved' => (int) $limitView['reserved'],
                'per_run' => (int) $limitView['per_run'],
            ];
            $campaign = max(0, $limits['daily'] - $limits['reserved']);
            $sent = $this->outbox->sentSince('email', $now->modify('-24 hours')->format(DailyWindow::DATETIME_FORMAT));
            $zero = ['sent' => 0, 'skipped' => 0, 'failed' => 0, 'pending' => 0];
            $payload = [
                'now' => $now->format(self::ISO),
                'edition' => null,
                'admin' => ($user['role'] ?? '') === 'admin',
                'mail' => [
                    'daily' => $limits['daily'], 'reserved' => $limits['reserved'], 'campaign' => $campaign,
                    'per_run' => $limits['per_run'], 'sent_24h' => $sent, 'remaining' => max(0, $campaign - $sent),
                    'waiting' => $this->outbox->dueCount('email', $at),
                    'source' => (string) $limitView['source'], 'status' => (string) $limitView['status'],
                    'updated_at' => $limitView['updated_at'], 'updated_by' => $limitView['updated_by'],
                ],
                'totals' => ['email' => $zero, 'in_app' => $zero],
                'history' => [],
                'upcoming' => [],
            ];
            $edition = $this->editions->active();

            if ($edition === null) {
                return Result::ok($payload);
            }

            $id = (int) $edition['id'];
            $rows = $this->dispatches->recent($id, self::HISTORY_LIMIT);
            $ids = array_map('intval', array_column($rows, 'id'));
            $counts = $this->outbox->countsFor($ids);
            $issues = $this->outbox->issuesFor($ids);
            $totals = $this->outbox->totalsForEdition($id);
            $history = [];

            foreach ($rows as $row) {
                $dispatchId = (int) $row['id'];
                $payloadJson = json_decode((string) ($row['payload'] ?? ''), true);
                $history[] = [
                    'id' => $dispatchId,
                    'kind' => (string) $row['kind'],
                    'label' => self::KIND_LABELS[$row['kind']] ?? (string) $row['kind'],
                    'audience' => (string) $row['audience'],
                    'status' => (string) $row['status'],
                    'reason' => $row['reason'] === null ? null : (string) $row['reason'],
                    'due_at' => DailyWindow::parse((string) $row['due_at'])->format(self::ISO),
                    'created_at' => gmdate(self::ISO, (int) $row['created_ts']),
                    'completed_at' => empty($row['completed_at']) ? null : DailyWindow::parse((string) $row['completed_at'])->format(self::ISO),
                    'recipients' => (int) $row['recipients'],
                    'runoffs' => is_array($payloadJson) ? count($payloadJson['runoff_ids'] ?? []) : 0,
                    'channels' => $counts[$dispatchId] ?? [],
                    'issues' => $issues[$dispatchId] ?? [],
                ];
            }

            return Result::ok([
                'edition' => ['id' => $id, 'year' => (int) $edition['award_year'], 'phase' => (string) $edition['phase']],
                'totals' => ['email' => array_replace($zero, $totals['email'] ?? []), 'in_app' => array_replace($zero, $totals['in_app'] ?? [])],
                'history' => $history,
                'upcoming' => self::forecast($edition, $this->windows->forEdition($id), $this->runoffs->forEdition($id),
                    $this->state->forEdition($id), $this->dispatches->keys($id), $now),
            ] + $payload);
        });
    }

    /**
     * What the dispatcher will send, given things as they are now. It runs the planner at "now" and at every future
     * moment something changes (a period opens or closes, a closing reminder falls due, a periodic slot arrives),
     * carrying the ledger and the periodic state forward exactly as CommsService does. So it can never disagree
     * with the real rules. It only shows messages that will be sent, not ones that would be skipped, and it cannot
     * foresee a phase change or an early close, which a person decides.
     *
     * @param array<string, mixed> $edition
     * @param array<string, array<string, mixed>> $windows
     * @param array<int, array<string, mixed>> $runoffs
     * @param array<string, array{last_message_at?: ?string, last_periodic_slot?: int}> $state
     * @param array<string, true> $existing
     * @return list<array{kind: string, label: string, audience: string, at: string, due_now: bool}>
     */
    public static function forecast(array $edition, array $windows, array $runoffs, array $state, array $existing,
        DateTimeImmutable $now
    ): array {
        $lead = max(1, (int) ($edition['reminder_lead_hours'] ?? 48));
        $days = max(1, (int) ($edition['periodic_email_days'] ?? 5));
        $horizon = $now->modify('+' . self::HORIZON_DAYS . ' days');
        $instants = [];
        $add = static function (DateTimeImmutable $time) use (&$instants, $now, $horizon): void {
            if ($time > $now && $time <= $horizon) {
                $instants[$time->getTimestamp()] = $time;
            }
        };

        foreach (array_merge(array_values($windows), array_values($runoffs)) as $period) {
            $closes = DailyWindow::parse((string) $period['closes_at']);
            $add(DailyWindow::parse((string) $period['opens_at']));
            $add($closes);
            $add($closes->modify("-{$lead} hours"));
        }

        foreach ($windows as $window) {
            $opens = DailyWindow::parse((string) $window['opens_at']);
            $closes = DailyWindow::parse((string) $window['closes_at']);

            for ($k = 1; $k <= 180; $k++) {
                $slot = $opens->modify('+' . ($k * $days) . ' days');

                if ($slot >= $closes) {
                    break;
                }

                $add($slot);
            }
        }

        ksort($instants);
        $items = [];

        foreach ([$now, ...array_values($instants)] as $at) {
            foreach (CommsPlanner::plan($edition, $windows, $runoffs, $state, $existing, $at) as $intent) {
                $existing[$intent['key']] = true;
                $stream = $intent['stream'];
                $slot = $intent['periodic_slot'];
                $before = $stream === null ? [] : ($state[$stream] ?? []);

                if ($intent['skip_reason'] !== null) {
                    if ($stream !== null && $slot !== null) {
                        $state[$stream] = ['last_message_at' => $before['last_message_at'] ?? null,
                            'last_periodic_slot' => max((int) ($before['last_periodic_slot'] ?? 0), (int) $slot)];
                    }

                    continue; // a skipped message is never sent, so it is not shown
                }

                if ($stream !== null) {
                    $state[$stream] = ['last_message_at' => $at->format(DailyWindow::DATETIME_FORMAT),
                        'last_periodic_slot' => max((int) ($before['last_periodic_slot'] ?? 0), (int) ($slot ?? 0))];
                }

                $items[] = [
                    'kind' => $intent['kind'],
                    'label' => self::KIND_LABELS[$intent['kind']] ?? $intent['kind'],
                    'audience' => $intent['audience'],
                    'at' => $at->format(self::ISO),
                    'due_now' => $at == $now,
                ];
            }
        }

        return array_slice($items, 0, self::UPCOMING_LIMIT);
    }
}