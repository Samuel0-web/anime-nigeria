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
use App\Services\NotificationService;
use DateTimeImmutable;

/**
 * Turns what CommsPlanner decided into ledger rows. tick() runs in one transaction under the active edition's row
 * lock: every due message is claimed under its unique key (a rerun or a concurrent run claims nothing twice),
 * member messages are queued in the outbox (the sender delivers them, Stage 7b-2), skipped messages are recorded
 * with their reason, and staff heads-ups are sent in-app to admins and moderators once per event.
 *
 * It only ever notifies and queues. It never calculates results, creates a revision or moves a phase.
 */
final class CommsService {
    /** The ledger key of the winners announcement, and the planner's reason for skipping it after 24 hours. */
    private const WINNERS_KEY = 'winners_published';
    private const STALE = 'stale';

    private static ?self $instance = null;

    public function __construct(private AnaaEdition $editions, private AnaaPhaseWindow $windows, private AnaaRunoff $runoffs,
        private AnaaDispatch $dispatches, private AnaaOutbox $outbox, private AnaaCommState $state, private CommsAudience $audience
    ) {}

    public static function make(): self {
        $db = Database::connection();

        return self::$instance ??= new self(new AnaaEdition($db), new AnaaPhaseWindow($db), new AnaaRunoff($db),
            new AnaaDispatch($db), new AnaaOutbox($db), new AnaaCommState($db), new CommsAudience($db));
    }

    /** What would be planned right now. Writes nothing. */
    public function preview(?DateTimeImmutable $now = null): array {
        $now ??= DailyWindow::now();
        $edition = $this->editions->active();

        if ($edition === null) {
            return [];
        }

        $id = (int) $edition['id'];

        return CommsPlanner::plan($edition, $this->windows->forEdition($id), $this->runoffs->forEdition($id),
            $this->state->forEdition($id), $this->dispatches->keys($id), $now);
    }

    /** @return array{edition: ?int, planned: int, queued: int, skipped: int, staff: int, outbox_rows: int} */
    public function tick(?DateTimeImmutable $now = null): array {
        $now ??= DailyWindow::now();
        $active = $this->editions->active();
        $totals = ['edition' => null, 'planned' => 0, 'queued' => 0, 'skipped' => 0, 'staff' => 0, 'outbox_rows' => 0];

        if ($active === null) {
            return $totals;
        }

        return Database::transaction(function () use ($active, $now, $totals): array {
            $edition = $this->editions->find((int) $active['id'], true); // serialises with staff actions and other ticks

            if ($edition === null || (int) ($edition['is_active'] ?? 0) !== 1) {
                return $totals;
            }

            $id = (int) $edition['id'];
            $totals['edition'] = (int) $edition['award_year'];
            $intents = CommsPlanner::plan($edition, $this->windows->forEdition($id), $this->runoffs->forEdition($id),
                $this->state->forEdition($id), $this->dispatches->keys($id), $now);
            $totals['planned'] = count($intents);

            foreach ($intents as $intent) {
                $this->apply($edition, $intent, $now, $totals);
            }

            return $totals;
        });
    }

    /**
     * Makes sure the winners announcement is going out, without waiting for the dispatcher.
     *
     *  - Not in the ledger: it is queued however long ago the winners were published (the 24 hour stale rule applies
     *    to the dispatcher only).
     *  - In the ledger as skipped solely because of that 24 hour rule ('stale'): the same ledger row is switched back
     *    to queued, in place, and queued through the outbox.
     *  - Anything else (queued, completed, or skipped for another reason): left exactly as it is.
     *
     * The unique dispatch key means there can never be a second campaign, and delivery stays the sender's job under
     * its usual caps, retries and circuit breaker. Call inside the caller's transaction, with the edition row locked
     * and still in winners.
     *
     * @param array<string, mixed> $edition
     * @return string 'queued' (new row), 'requeued' (stale row revived) or 'existing'
     */
    public function ensureWinnersCampaign(array $edition, DateTimeImmutable $now): string {
        $editionId = (int) $edition['id'];
        $row = $this->dispatches->rowOf($editionId, self::WINNERS_KEY);

        if ($row === null) {
            $intent = $this->winnersIntent($edition, $now);

            if ($intent === null) {
                return 'existing';
            }

            $totals = ['queued' => 0, 'skipped' => 0, 'staff' => 0, 'outbox_rows' => 0];
            $this->apply($edition, ['skip_reason' => null] + $intent, $now, $totals);

            return $totals['queued'] > 0 ? 'queued' : 'existing';
        }

        if ($row['status'] !== 'skipped' || $row['reason'] !== self::STALE) {
            return 'existing';
        }

        $id = $this->dispatches->reviveSkipped($editionId, self::WINNERS_KEY, self::STALE);

        if ($id === null) {
            return 'existing';
        }

        $at = $now->format(DailyWindow::DATETIME_FORMAT);
        $recipients = $this->audience->participants($now);
        $rows = $this->outbox->queue($id, $recipients, $at);
        $this->dispatches->finish($id, $rows === 0 ? 'completed' : 'queued', count($recipients),
            $rows === 0 ? 'no_recipients' : null, $rows === 0 ? $at : null);

        return 'requeued';
    }

    /**
     * @return string 'missing', 'stale' (skipped only by the 24 hour rule, archiving will queue it), 'skipped'
     *                (skipped for another reason, left alone) or 'exists'
     */
    public function winnersCampaignState(int $editionId): string {
        $row = $this->dispatches->rowOf($editionId, self::WINNERS_KEY);

        return match (true) {
            $row === null => 'missing',
            $row['status'] !== 'skipped' => 'exists',
            $row['reason'] === self::STALE => 'stale',
            default => 'skipped',
        };
    }

    /** The winners announcement still missing from the ledger, as the planner builds it. Writes nothing. */
    private function winnersIntent(array $edition, DateTimeImmutable $now): ?array {
        $intents = CommsPlanner::plan(['is_active' => 1] + $edition, [], [], [],
            $this->dispatches->keys((int) $edition['id']), $now);

        foreach ($intents as $intent) {
            if ($intent['kind'] === 'winners_published') {
                return $intent;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $edition
     * @param array<string, mixed> $intent
     * @param array<string, mixed> $totals
     */
    private function apply(array $edition, array $intent, DateTimeImmutable $now, array &$totals): void {
        $editionId = (int) $edition['id'];
        $at = $now->format(DailyWindow::DATETIME_FORMAT);

        if ($intent['skip_reason'] !== null) {
            $id = $this->dispatches->claim($editionId, $intent['kind'], $intent['key'], $intent['audience'], 'skipped',
                $intent['skip_reason'], $intent['payload'], $intent['due_at']);

            if ($id === null) {
                return;
            }

            $this->dispatches->finish($id, 'skipped', 0, $intent['skip_reason'], $at);
            $totals['skipped']++;

            if ($intent['stream'] !== null && $intent['periodic_slot'] !== null) {
                $this->state->record($editionId, $intent['stream'], null, (int) $intent['periodic_slot']); // the slot is used up
            }

            return;
        }

        $id = $this->dispatches->claim($editionId, $intent['kind'], $intent['key'], $intent['audience'], 'queued',
            null, $intent['payload'], $intent['due_at']);

        if ($id === null) {
            return; // already in the ledger: the unique key is the guard
        }

        if ($intent['audience'] === 'staff') {
            $copy = CommsMessages::staff($intent['kind'], (int) $edition['award_year']);
            $count = NotificationService::sendToRole(['admin', 'moderator'], 'nomination', $copy['title'],
                $copy['description'], $copy['url'], $copy['cta']);
            $this->dispatches->finish($id, 'completed', $count, $count === 0 ? 'no_recipients' : null, $at);
            $totals['staff']++;
        } else {
            $recipients = $this->recipients($editionId, $intent, $now);
            $rows = $this->outbox->queue($id, $recipients, $at);
            $this->dispatches->finish($id, $rows === 0 ? 'completed' : 'queued', count($recipients),
                $rows === 0 ? 'no_recipients' : null, $rows === 0 ? $at : null);
            $totals['queued']++;
            $totals['outbox_rows'] += $rows;
        }

        if ($intent['stream'] !== null) {
            $this->state->record($editionId, $intent['stream'], $at, (int) ($intent['periodic_slot'] ?? 0));
        }
    }

    /**
     * @param array<string, mixed> $intent
     * @return list<array{user_id: int, email: bool, in_app: bool}>
     */
    private function recipients(int $editionId, array $intent, DateTimeImmutable $now): array {
        if (!str_starts_with((string) $intent['kind'], 'runoff_')) {
            return $this->audience->participants($now);
        }

        $wanted = array_map('intval', $intent['payload']['runoff_ids'] ?? []);
        $rows = array_values(array_filter($this->runoffs->forEdition($editionId),
            static fn (array $r): bool => in_array((int) $r['id'], $wanted, true)));

        return $this->audience->runoffVoters($rows, $now);
    }
}