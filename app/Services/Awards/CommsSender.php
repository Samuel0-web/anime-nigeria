<?php
declare(strict_types=1);

namespace App\Services\Awards;

use App\Core\Config;
use App\Core\Logger;
use App\Database\Database;
use App\Mail\Mail;
use App\Mail\SmtpMailer;
use App\Mail\Templates\AwardCampaign;
use App\Models\AnaaCategory;
use App\Models\AnaaDispatch;
use App\Models\AnaaEdition;
use App\Models\AnaaOutbox;
use App\Models\AnaaPhaseWindow;
use App\Models\AnaaRunoff;
use App\Models\UserPreference;
use App\Services\NotificationService;
use App\Services\SystemConfigService;
use DateTimeImmutable;
use PDO;

/**
 * Delivers what CommsService queued. Email goes through Mail::sendOptional (so the member's optional-email
 * preference is honoured centrally) and is capped: at most ANAA_MAIL_PER_RUN per run, and never more than
 * ANAA_MAIL_DAILY_LIMIT minus ANAA_MAIL_RESERVED in any rolling 24 hours, so the mandatory security emails
 * always have room. Rows over the cap stay pending and carry over: nothing is discarded because of the cap.
 *
 * A row is skipped (kept, with a reason) when it is no longer true (expired), the member opted out, is no
 * longer eligible, has no verified email, or cannot vote in the runoff. A failed send is retried with a
 * growing delay and marked failed after MAX_ATTEMPTS; three failures in a row stop the run (an SMTP outage must
 * not burn every member's attempts). In-app messages are plain inserts: not capped.
 */
final class CommsSender {
    public const MAX_ATTEMPTS = 5;

    private const BACKOFF_MINUTES = [1 => 10, 2 => 30, 3 => 120, 4 => 360];
    private const BREAKER = 3;
    private const IN_APP_BATCH = 200;
    private const STREAM_OF = [
        'nominations_open' => 'nominations', 'nominations_closing' => 'nominations', 'periodic_nominations' => 'nominations',
        'voting_open' => 'voting', 'voting_closing' => 'voting', 'periodic_voting' => 'voting',
    ];

    private AnaaOutbox $outbox;
    private AnaaDispatch $dispatches;
    private AnaaEdition $editions;
    private AnaaPhaseWindow $windows;
    private AnaaRunoff $runoffs;
    private AnaaCategory $categories;
    private CommsAudience $audience;
    private UserPreference $preferences;
    /** @var array{daily: int, reserved: int, per_run: int, seconds: int} */
    private array $limits;
    /** @var array<int, ?array<string, mixed>> */
    private array $contexts = [];

    /** @param array{daily?: int, reserved?: int, per_run?: int, seconds?: int} $limits */
    public function __construct(private PDO $db, private Mail $mail, private string $appUrl, array $limits) {
        $this->outbox = new AnaaOutbox($db);
        $this->dispatches = new AnaaDispatch($db);
        $this->editions = new AnaaEdition($db);
        $this->windows = new AnaaPhaseWindow($db);
        $this->runoffs = new AnaaRunoff($db);
        $this->categories = new AnaaCategory($db);
        $this->audience = new CommsAudience($db);
        $this->preferences = new UserPreference($db);
        $this->limits = [
            'daily' => max(0, (int) ($limits['daily'] ?? 450)),
            'reserved' => max(0, (int) ($limits['reserved'] ?? 100)),
            'per_run' => max(1, (int) ($limits['per_run'] ?? 20)),
            'seconds' => max(5, (int) ($limits['seconds'] ?? 50)),
        ];
    }

    /** The mail construction the application bootstrap uses, and the limits from .env. No web session is started. */
    public static function make(): self {
        $appUrl = (string) Config::get('APP_URL', '');

        return new self(Database::connection(), new Mail(new SmtpMailer(), $appUrl), $appUrl, self::envLimits());
    }

    /** The effective caps: a saved admin override, otherwise the server environment defaults. */
    public static function envLimits(): array {
        $limits = SystemConfigService::make()->mailLimitsEffective();

        return [
            'daily' => (int) $limits['daily'],
            'reserved' => (int) $limits['reserved'],
            'per_run' => (int) $limits['per_run'],
        ];
    }

    /** Emails the campaigns may still send now: the campaign budget minus what went out in the last 24 hours. */
    public function budget(DateTimeImmutable $now): int {
        $campaign = max(0, $this->limits['daily'] - $this->limits['reserved']);
        $sent = $this->outbox->sentSince('email', $now->modify('-24 hours')->format(DailyWindow::DATETIME_FORMAT));

        return max(0, $campaign - $sent);
    }

    /** @return array{in_app_sent: int, email_sent: int, skipped: int, expired: int, retried: int, failed: int, deferred: int, breaker: bool, budget: int} */
    public function run(?DateTimeImmutable $now = null): array {
        $now ??= DailyWindow::now();
        $at = $now->format(DailyWindow::DATETIME_FORMAT);
        $deadline = microtime(true) + $this->limits['seconds'];
        $out = ['in_app_sent' => 0, 'email_sent' => 0, 'skipped' => 0, 'expired' => 0, 'retried' => 0, 'failed' => 0,
            'deferred' => 0, 'breaker' => false, 'budget' => 0];
        $this->contexts = [];

        $this->deliverInApp($now, $at, $deadline, $out);
        $this->deliverEmail($now, $at, $deadline, $out);
        $this->dispatches->completeSettled($at);
        $out['deferred'] = $this->outbox->dueCount('email', $at);
        $out['budget'] = $this->budget($now);

        return $out;
    }

    // =========================================================================
    // Channels
    // =========================================================================
    private function deliverInApp(DateTimeImmutable $now, string $at, float $deadline, array &$out): void {
        while (microtime(true) < $deadline) {
            $rows = $this->outbox->due('in_app', $at, self::IN_APP_BATCH);

            if ($rows === []) {
                return;
            }

            $users = $this->users(array_column($rows, 'user_id'));

            foreach ($rows as $row) {
                $this->deliver($row, $users[(int) $row['user_id']] ?? null, $now, $at, $out);
            }

            if (count($rows) < self::IN_APP_BATCH) {
                return;
            }
        }
    }

    private function deliverEmail(DateTimeImmutable $now, string $at, float $deadline, array &$out): void {
        $budget = $this->budget($now);
        $attempted = 0;
        $consecutive = 0;

        while ($budget > 0 && $attempted < $this->limits['per_run'] && microtime(true) < $deadline) {
            $rows = $this->outbox->due('email', $at, min($this->limits['per_run'] - $attempted, $budget));

            if ($rows === []) {
                return;
            }

            $users = $this->users(array_column($rows, 'user_id'));

            foreach ($rows as $row) {
                if (microtime(true) >= $deadline) {
                    return;
                }

                $result = $this->deliver($row, $users[(int) $row['user_id']] ?? null, $now, $at, $out);

                if ($result === 'sent') {
                    $budget--;
                    $attempted++;
                    $consecutive = 0;
                } elseif ($result !== 'skipped') {
                    $attempted++;

                    if (++$consecutive >= self::BREAKER) {
                        $out['breaker'] = true;

                        return;
                    }
                }
            }
        }
    }

    // =========================================================================
    // One row
    // =========================================================================
    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed>|null $user
     * @return string 'sent', 'skipped', 'retry' or 'failed'
     */
    private function deliver(array $row, ?array $user, DateTimeImmutable $now, string $at, array &$out): string {
        $id = (int) $row['id'];
        $channel = (string) $row['channel'];
        $skip = function (string $reason) use ($id, &$out): string {
            $this->outbox->markSkipped($id, $reason);
            $out['skipped']++;
            $reason === 'expired' && $out['expired']++;

            return 'skipped';
        };

        $context = $this->context((int) $row['dispatch_id'], $now);

        if ($context === null) {
            return $skip('expired');
        }

        if ($user === null) {
            return $skip('ineligible');
        }

        try {
            Participation::assertMember($user, $now);
        } catch (AwardsException) {
            return $skip('ineligible');
        }

        if ($channel === 'email' && ($user['email_verified_at'] === null || (string) $user['email'] === '')) {
            return $skip('no_verified_email');
        }

        if ($channel === 'in_app' && (string) $user['role'] !== 'member') {
            return $skip('not_member');
        }

        $userId = (int) $user['id'];

        try {
            $allowed = $this->preferences->allows($userId, $channel === 'email' ? 'optional_emails_enabled' : 'notifications_enabled');
        } catch (\Throwable $e) {
            Logger::error($e);

            return $this->fail($row, $now, 'preference_unreadable', $out);
        }

        if (!$allowed) {
            return $skip('opted_out');
        }

        $runoffs = $context['runoffs'];

        if (str_starts_with($context['kind'], 'runoff_')) {
            $runoffs = $this->audience->runoffsFor($context['runoffs'], $userId);

            if ($runoffs === []) {
                return $skip('not_eligible');
            }
        }

        $names = [];
        $lastDay = $context['last_day'];

        foreach ($runoffs as $runoff) {
            $name = $context['names'][(int) $runoff['category_id']] ?? '';
            $name !== '' && $names[] = $name;
            $lastDay = $lastDay === null ? (string) $runoff['last_day'] : max($lastDay, (string) $runoff['last_day']);
        }

        $copy = CommsMessages::member($context['kind'], $context['year'], $lastDay, $names);

        if ($channel === 'in_app') {
            $ok = NotificationService::send($userId, 'anime_award', $copy['in_app']['title'], $copy['in_app']['description'],
                $copy['cta']['path'], $copy['cta']['label']) !== null;
        } else {
            $url = rtrim($this->appUrl, '/') . $copy['cta']['path'];
            $name = (string) $user['fullname'];

            try {
                $ok = $this->mail->sendOptional($userId, (string) $user['email'], $copy['subject'],
                    AwardCampaign::render($name, $copy['heading'], $copy['paragraphs'], $copy['cta']['label'], $url),
                    AwardCampaign::text($name, $copy['heading'], $copy['paragraphs'], $copy['cta']['label'], $url));
            } catch (\Throwable $e) {
                Logger::error($e);
                $ok = false;
            }
        }

        if (!$ok) {
            return $this->fail($row, $now, $channel === 'email' ? 'send_failed' : 'notify_failed', $out);
        }

        $this->outbox->markSent($id, $at);
        $out[$channel === 'email' ? 'email_sent' : 'in_app_sent']++;

        return 'sent';
    }

    /** @param array<string, mixed> $row */
    private function fail(array $row, DateTimeImmutable $now, string $reason, array &$out): string {
        $attempts = (int) $row['attempts'] + 1;

        if ($attempts >= self::MAX_ATTEMPTS) {
            $this->outbox->markFailed((int) $row['id'], $attempts, $reason);
            $out['failed']++;

            return 'failed';
        }

        $next = $now->modify('+' . self::BACKOFF_MINUTES[$attempts] . ' minutes')->format(DailyWindow::DATETIME_FORMAT);
        $this->outbox->reschedule((int) $row['id'], $attempts, $next, $reason);
        $out['retried']++;

        return 'retry';
    }

    // =========================================================================
    // Is the message still true? (cached per dispatch for the run)
    // =========================================================================
    /** @return array{kind: string, year: int, last_day: ?string, runoffs: list<array<string, mixed>>, names: array<int, string>}|null null = expired */
    private function context(int $dispatchId, DateTimeImmutable $now): ?array {
        if (!array_key_exists($dispatchId, $this->contexts)) {
            $this->contexts[$dispatchId] = $this->buildContext($dispatchId, $now);
        }

        return $this->contexts[$dispatchId];
    }

    private function buildContext(int $dispatchId, DateTimeImmutable $now): ?array {
        $dispatch = $this->dispatches->find($dispatchId);
        $edition = $dispatch === null ? null : $this->editions->find((int) $dispatch['edition_id']);

        if ($dispatch === null || $edition === null) {
            return null;
        }

        $editionId = (int) $edition['id'];
        $kind = (string) $dispatch['kind'];
        $base = ['kind' => $kind, 'year' => (int) $edition['award_year'], 'last_day' => null, 'runoffs' => [], 'names' => []];

        if ($kind === 'winners_published') {
            return $base; // winners stay true
        }

        if (isset(self::STREAM_OF[$kind])) {
            $stream = self::STREAM_OF[$kind];
            $window = $this->windows->forEdition($editionId)[$stream] ?? null;

            if ($edition['phase'] !== $stream || $window === null || PhaseStatus::windowState($window, $now)['period'] === 'closed') {
                return null; // the period closed or the edition moved on
            }

            return ['last_day' => (string) $window['last_day']] + $base;
        }

        if (str_starts_with($kind, 'runoff_') && $edition['phase'] === 'voting') {
            $payload = json_decode((string) ($dispatch['payload'] ?? ''), true);
            $wanted = is_array($payload) ? array_map('intval', $payload['runoff_ids'] ?? []) : [];
            $live = array_values(array_filter($this->runoffs->forEdition($editionId), static fn (array $r): bool
                => in_array((int) $r['id'], $wanted, true) && ($r['review_decision'] ?? null) !== 'voided'
                    && PhaseStatus::windowState($r, $now)['period'] !== 'closed'));

            if ($live === []) {
                return null; // every runoff in the message has closed or been voided
            }

            $names = [];

            foreach ($this->categories->forEdition($editionId) as $category) {
                $names[(int) $category['id']] = (string) $category['name'];
            }

            return ['runoffs' => $live, 'names' => $names] + $base;
        }

        return null;
    }

    /** @return array<int, array<string, mixed>> */
    private function users(array $ids): array {
        $ids = array_values(array_unique(array_map('intval', $ids)));

        if ($ids === []) {
            return [];
        }

        $stmt = $this->db->prepare('SELECT id, fullname, email, role, email_verified_at, banned_at, deleted_at, suspended_until
            FROM users WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute($ids);
        $users = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $users[(int) $row['id']] = $row;
        }

        return $users;
    }
}