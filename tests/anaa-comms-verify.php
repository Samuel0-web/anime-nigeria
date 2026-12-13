<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script must be run from the command line.\n");
    exit(1);
}

require_once __DIR__ . '/../vendor/autoload.php';

Dotenv\Dotenv::createImmutable(__DIR__ . '/..')->safeLoad();

define('ROOT_PATH', dirname(__DIR__));
define('PUBLIC_PATH', ROOT_PATH . '/public');
define('STORAGE_PATH', ROOT_PATH . '/storage');

require_once __DIR__ . '/anaa-fixture.php';

use App\Database\Database;
use App\Models\AnaaDispatch;
use App\Models\AnaaOutbox;
use App\Services\Awards\CommsAudience;
use App\Services\Awards\CommsMessages;
use App\Services\Awards\CommsPlanner;
use App\Services\Awards\CommsService;
use App\Services\Awards\DailyWindow;
use App\Services\Awards\ResultsService;
use App\Mail\Mail;
use App\Mail\Mailer;
use App\Mail\Templates\AwardCampaign;
use App\Models\AnaaRunoff;
use App\Models\UserPreference;
use App\Services\Awards\CommsSender;
use App\Services\Awards\RunoffService;
use App\Services\Awards\CommsReport;

$pass = 0;
$fail = 0;

$check = function (string $name, bool $ok) use (&$pass, &$fail): void {
    $ok ? $pass++ : $fail++;
    fwrite($ok ? STDOUT : STDERR, ($ok ? '  PASS  ' : '  FAIL  ') . $name . PHP_EOL);
};

/** Stands in for SMTP: records what would be sent, or throws when told to fail. */
final class CommsStubMailer implements Mailer {
    /** @var list<array{to: string, subject: string, html: string, text: ?string}> */
    public array $sent = [];
    public bool $fail = false;

    public function send(string $to, string $subject, string $html, ?string $text = null): bool {
        if ($this->fail) {
            throw new RuntimeException('stub failure');
        }

        $this->sent[] = ['to' => $to, 'subject' => $subject, 'html' => $html, 'text' => $text];

        return true;
    }
}

// =============================================================================
// The planner (pure: arrays and an injected clock)
// =============================================================================
$win = static fn (string $opens, string $closes, array $extra = []): array => array_merge(
    ['opens_at' => $opens, 'closes_at' => $closes, 'closed_early_at' => null, 'review_confirmed_at' => null], $extra);
$ro = static fn (int $id, string $opens, string $closes, array $extra = []): array => array_merge(
    ['id' => $id, 'opens_at' => $opens, 'closes_at' => $closes, 'closed_early_at' => null, 'review_decision' => null], $extra);
$plan = static fn (array $edition, array $windows, array $runoffs, array $state, array $existing, string $now): array
    => CommsPlanner::plan($edition, $windows, $runoffs, $state, $existing, DailyWindow::parse($now));
$kinds = static fn (array $intents): array => array_map(
    static fn (array $i): string => $i['kind'] . ($i['skip_reason'] !== null ? ':' . $i['skip_reason'] : ''), $intents);
$pick = static function (array $intents, string $kind): ?array {
    foreach ($intents as $intent) {
        if ($intent['kind'] === $kind) {
            return $intent;
        }
    }

    return null;
};

$base = ['is_active' => 1, 'phase' => 'nominations', 'reminder_lead_hours' => 48, 'periodic_email_days' => 5, 'winners_published_at' => null];
$nom = $win('2087-03-01 06:00:00', '2087-03-21 00:00:00');

$check('an inactive edition plans nothing', $plan(['is_active' => null] + $base, ['nominations' => $nom], [], [], [], '2087-03-02 00:00:00') === []);
$check('coming soon plans nothing', $plan(['phase' => 'coming_soon'] + $base, ['nominations' => $nom], [], [], [], '2087-03-02 00:00:00') === []);
$check('an archived edition plans nothing', $plan(['phase' => 'archived'] + $base, ['nominations' => $nom], [], [], [], '2087-03-02 00:00:00') === []);
$check('a period that has not opened yet plans nothing', $plan($base, ['nominations' => $nom], [], [], [], '2087-03-01 05:59:59') === []);

$r = $plan($base, ['nominations' => $nom], [], [], [], '2087-03-01 06:00:00');
$check('the open message is due the moment the period opens', $kinds($r) === ['nominations_open'] && $r[0]['audience'] === 'members' && $r[0]['skip_reason'] === null);
$check('four days in there is still only the open message (no periodic yet)', $kinds($plan($base, ['nominations' => $nom], [], [], [], '2087-03-05 06:00:00')) === ['nominations_open']);
$check('a key already in the ledger is not planned again', $plan($base, ['nominations' => $nom], [], [], ['nominations_open' => true], '2087-03-01 06:00:00') === []);

$r = $plan($base, ['nominations' => $nom], [], [], ['nominations_open' => true], '2087-03-06 06:00:00');
$check('a periodic reminder is due every 5 days', $kinds($r) === ['periodic_nominations'] && $r[0]['key'] === 'periodic:nominations:1' && $r[0]['periodic_slot'] === 1);
$r = $plan($base, ['nominations' => $nom], [], ['nominations' => ['last_message_at' => '2087-03-06 05:00:00', 'last_periodic_slot' => 0]], ['nominations_open' => true], '2087-03-06 06:00:00');
$check('a periodic reminder within 24 hours of another message is skipped and the slot is consumed',
    $kinds($r) === ['periodic_nominations:recent_message'] && $r[0]['periodic_slot'] === 1);
$check('a slot already handled is never reconsidered',
    $plan($base, ['nominations' => $nom], [], ['nominations' => ['last_message_at' => null, 'last_periodic_slot' => 1]], ['nominations_open' => true], '2087-03-06 06:00:00') === []);
$check('a periodic reminder more than 24 hours late is skipped as stale',
    $kinds($plan($base, ['nominations' => $nom], [], [], ['nominations_open' => true], '2087-03-08 06:00:00')) === ['periodic_nominations:stale']);

$r = $plan($base, ['nominations' => $nom], [], [], ['nominations_open' => true], '2087-03-19 01:00:00');
$closing = $pick($r, 'nominations_closing');
$check('the closing reminder is due reminder_lead_hours before the close', $closing !== null && $closing['skip_reason'] === null && $closing['key'] === 'nominations_closing:20870321');
$check('a periodic reminder inside the closing-soon window is skipped', ($pick($r, 'periodic_nominations')['skip_reason'] ?? null) === 'closing_soon');
$check('the closing reminder is not due earlier', $pick($plan($base, ['nominations' => $nom], [], [], ['nominations_open' => true], '2087-03-18 23:59:59'), 'nominations_closing') === null);

$short = $win('2087-03-01 06:00:00', '2087-03-02 00:00:00');
$check('a period shorter than the lead gets no closing reminder (recorded as skipped)',
    ($pick($plan($base, ['nominations' => $short], [], [], ['nominations_open' => true], '2087-03-01 07:00:00'), 'nominations_closing')['skip_reason'] ?? null) === 'short_period');

$extended = $win('2087-03-01 06:00:00', '2087-03-25 00:00:00');
$r = $plan($base, ['nominations' => $extended], [], [], ['nominations_open' => true, 'nominations_closing:20870321' => true], '2087-03-23 01:00:00');
$ext = $pick($r, 'nominations_closing');
$check('extending a period earns a new closing reminder for the new close',
    $ext !== null && $ext['key'] === 'nominations_closing:20870325' && $ext['skip_reason'] === null);

$r = $plan($base, ['nominations' => $nom], [], [], [], '2087-03-21 00:00:00');
$check('a closed period needing review tells staff, and the missed open message is recorded as skipped',
    in_array('review_nominations', $kinds($r), true) && in_array('nominations_open:window_closed', $kinds($r), true)
    && $pick($r, 'review_nominations')['audience'] === 'staff');
$early = $win('2087-03-01 06:00:00', '2087-03-21 00:00:00', ['closed_early_at' => '2087-03-05 12:00:00']);
$r = $plan($base, ['nominations' => $early], [], [], ['nominations_open' => true], '2087-03-05 13:00:00');
$check('an early close also tells staff, due at the moment it closed', ($pick($r, 'review_nominations')['due_at'] ?? null) === '2087-03-05 12:00:00');
$check('a period whose review is confirmed does not ask for review',
    $pick($plan($base, ['nominations' => $win('2087-03-01 06:00:00', '2087-03-21 00:00:00', ['review_confirmed_at' => '2087-03-21 01:00:00'])], [], [], ['nominations_open' => true], '2087-03-21 02:00:00'), 'review_nominations') === null);
$check('once voting has begun, a never-sent nominations open message is recorded as skipped',
    $kinds($plan(['phase' => 'voting'] + $base, ['nominations' => $nom], [], [], [], '2087-03-25 00:00:00')) === ['nominations_open:phase_passed']);

$voting = ['phase' => 'voting'] + $base;
$votWin = ['voting' => $win('2087-04-01 06:00:00', '2087-04-02 00:00:00', ['review_confirmed_at' => '2087-04-02 01:00:00'])];
$runoffs = [10 => $ro(1, '2087-04-03 06:00:00', '2087-04-06 00:00:00'), 11 => $ro(2, '2087-04-03 06:00:00', '2087-04-06 00:00:00'),
    12 => $ro(3, '2087-04-03 06:00:00', '2087-04-06 00:00:00', ['review_decision' => 'voided'])];
$r = $plan($voting, $votWin, $runoffs, [], ['voting_open' => true], '2087-04-03 05:00:00');
$check('a runoff that has not opened plans nothing', $pick($r, 'runoff_open') === null);
$r = $plan($voting, $votWin, $runoffs, [], ['voting_open' => true], '2087-04-03 07:00:00');
$open = $pick($r, 'runoff_open');
$check('the runoff open message covers only the live (not voided) runoffs',
    $open !== null && $open['key'] === 'runoff_open:20870403060000' && $open['payload'] === ['runoff_ids' => [1, 2]] && $open['skip_reason'] === null);
$check('no runoff closing reminder before it is due', $pick($r, 'runoff_closing') === null);
$r = $plan($voting, $votWin, $runoffs, [], ['voting_open' => true, 'runoff_open:20870403060000' => true], '2087-04-04 01:00:00');
$check('the runoff closing reminder is due reminder_lead_hours before the close',
    ($pick($r, 'runoff_closing')['key'] ?? null) === 'runoff_closing:20870406000000' && ($pick($r, 'runoff_closing')['payload'] ?? null) === ['runoff_ids' => [1, 2]]);
$check('there are no periodic reminders for runoffs', array_filter($kinds($r), static fn (string $k): bool => str_contains($k, 'periodic')) === []);
$twoDay = [10 => $ro(1, '2087-04-03 06:00:00', '2087-04-05 00:00:00'), 11 => $ro(2, '2087-04-03 06:00:00', '2087-04-05 00:00:00')];
$check('a runoff shorter than the lead gets no closing reminder (recorded as skipped)',
    ($pick($plan($voting, $votWin, $twoDay, [], ['voting_open' => true], '2087-04-03 07:00:00'), 'runoff_closing')['skip_reason'] ?? null) === 'short_period');
$partial = [10 => $ro(1, '2087-04-03 06:00:00', '2087-04-06 00:00:00', ['closed_early_at' => '2087-04-04 10:00:00']), 11 => $ro(2, '2087-04-03 06:00:00', '2087-04-06 00:00:00')];
$check('staff are not told while a runoff is still open', $pick($plan($voting, $votWin, $partial, [], ['voting_open' => true], '2087-04-04 12:00:00'), 'runoffs_closed') === null);
$r = $plan($voting, $votWin, $runoffs, [], ['voting_open' => true], '2087-04-06 01:00:00');
$check('once every live runoff has closed, staff are told once (voided runoffs do not count)',
    ($pick($r, 'runoffs_closed')['key'] ?? null) === 'runoffs_closed:20870406000000' && $pick($r, 'runoffs_closed')['audience'] === 'staff');

$won = ['phase' => 'winners', 'winners_published_at' => '2087-05-01 10:00:00'] + $base;
$r = $plan($won, [], [], [], [], '2087-05-01 11:00:00');
$check('winners published goes out once, due when they were published', $kinds($r) === ['winners_published'] && $r[0]['due_at'] === '2087-05-01 10:00:00');
$check('winners published more than 24 hours later is skipped as stale', $kinds($plan($won, [], [], [], [], '2087-05-02 11:00:00')) === ['winners_published:stale']);

// ============================ The "coming up" forecast =============================
$fc = static fn (array $edition, array $windows, array $runoffs, array $state, array $existing, string $now): array
    => CommsReport::forecast($edition, $windows, $runoffs, $state, $existing, DailyWindow::parse($now));

$f = $fc($base, ['nominations' => $nom], [], [], ['nominations_open' => true], '2087-03-02 00:00:00');
$check('the forecast lists each periodic reminder, the closing reminder and the staff heads-up, in order',
    array_column($f, 'kind') === ['periodic_nominations', 'periodic_nominations', 'periodic_nominations', 'nominations_closing', 'review_nominations']
    && array_column($f, 'at') === ['2087-03-06T06:00:00Z', '2087-03-11T06:00:00Z', '2087-03-16T06:00:00Z', '2087-03-19T00:00:00Z', '2087-03-21T00:00:00Z']);
$check('nothing is forecast before the edition reaches the phase',
    $fc(['phase' => 'coming_soon'] + $base, ['nominations' => $nom], [], [], [], '2087-03-02 00:00:00') === []);
$f = $fc($base, ['nominations' => $nom], [], [], ['nominations_open' => true], '2087-03-21 00:00:00');
$check('what is already due shows as due on the next run', count($f) === 1 && $f[0]['kind'] === 'review_nominations' && $f[0]['due_now'] === true);
$f = $fc($voting, $votWin, $runoffs, [], ['voting_open' => true], '2087-04-02 12:00:00');
$check('the forecast covers a runoff opening, its closing reminder and the all-closed heads-up',
    array_column($f, 'kind') === ['runoff_open', 'runoff_closing', 'runoffs_closed']
    && array_column($f, 'at') === ['2087-04-03T06:00:00Z', '2087-04-04T00:00:00Z', '2087-04-06T00:00:00Z']);

// ================================ Message copy =================================
$m = CommsMessages::member('voting_open', 2087, '2087-02-05');
$check('member messages use the agreed subject format', str_starts_with($m['subject'], 'Anime Nigeria Anime Awards 2087: '));
$check('the last day is written out in full', str_contains($m['paragraphs'][0], '5 February 2087') && $m['cta']['path'] === '/member/awards/voting');
$check('runoff messages name the tied categories', str_contains(implode(' ', CommsMessages::member('runoff_open', 2087, '2087-04-05', ['Best Anime', 'Best Opening'])['paragraphs']), 'Best Anime, Best Opening'));
$check('every member kind has copy and a real route', array_reduce(CommsPlanner::MEMBER_KINDS, static function (bool $ok, string $kind): bool {
    $c = CommsMessages::member($kind, 2087, '2087-02-05', ['A']);

    return $ok && $c['subject'] !== '' && in_array($c['cta']['path'], CommsMessages::ROUTES, true) && mb_strlen($c['in_app']['title']) <= 120 && mb_strlen($c['in_app']['description']) <= 255;
}, true));
$check('every staff kind has copy within the notification limits', array_reduce(CommsPlanner::STAFF_KINDS, static function (bool $ok, string $kind): bool {
    $c = CommsMessages::staff($kind, 2087);

    return $ok && mb_strlen($c['title']) <= 120 && mb_strlen($c['description']) <= 255 && $c['url'] === '/admin/awards/anaa/results';
}, true));
try {
    CommsMessages::member('nonsense', 2087);
    $threw = false;
} catch (InvalidArgumentException) {
    $threw = true;
}
$check('an unknown message kind is refused', $threw);

// =============================================================================
// The ledger, the outbox and the audience (a real edition, rolled back)
// =============================================================================
$pdo = Database::connection();
$admin = $pdo->query("SELECT * FROM users WHERE role = 'admin' AND banned_at IS NULL AND deleted_at IS NULL ORDER BY id LIMIT 1")->fetch();

if (!$admin) {
    fwrite(STDERR, "Needs at least one admin account in users.\n");
    exit(1);
}

$at = static fn (string $time): DateTimeImmutable => DailyWindow::parse($time);
$one = function (string $statement, array $params = []) use ($pdo): mixed {
    $stmt = $pdo->prepare($statement);
    $stmt->execute($params);

    return $stmt->fetchColumn();
};
$mk = function (string $name, string $role, array $extra = []) use ($pdo): array {
    $email = strtolower($name) . '-' . bin2hex(random_bytes(3)) . '@anaa-comms.invalid';
    $pdo->prepare('INSERT INTO users (fullname, email, role, email_verified_at, banned_at, suspended_until) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$name, $email, $role, array_key_exists('verified', $extra) ? $extra['verified'] : '2026-01-01 00:00:00',
            $extra['banned_at'] ?? null, $extra['suspended_until'] ?? null]);
    $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ?');
    $stmt->execute([(int) $pdo->lastInsertId()]);

    return $stmt->fetch();
};

$pdo->beginTransaction();

try {
    $pdo->exec('UPDATE anaa_editions SET is_active = NULL WHERE is_active = 1');
    $fx = anaaVotingFixture($pdo, $admin, 2087, 4, 'anaa-comms.invalid', 'cm');
    $editionId = $fx['edition_id'];
    $banned = $mk('CmBanned', 'member', ['banned_at' => '2026-01-01 00:00:00']);
    $suspended = $mk('CmSuspended', 'member', ['suspended_until' => '2099-01-01 00:00:00']);
    $unverified = $mk('CmUnverified', 'member', ['verified' => null]);
    $moderator = $mk('CmModerator', 'moderator');
    $admin2 = $mk('CmAdmin', 'admin');
    $svc = CommsService::make();
    $dispatch = fn (string $key): array|false => $pdo->query('SELECT * FROM anaa_dispatches WHERE edition_id = ' . $editionId
        . ' AND dispatch_key = ' . $pdo->quote($key))->fetch();
    $rows = fn (int $dispatchId, int $userId, string $channel): int => (int) $one(
        'SELECT COUNT(*) FROM anaa_outbox WHERE dispatch_id = ? AND user_id = ? AND channel = ?', [$dispatchId, $userId, $channel]);
    $count = fn (string $table): int => (int) $one("SELECT COUNT(*) FROM {$table}" . ($table === 'anaa_dispatches' ? " WHERE edition_id = {$editionId}" : ''));

    // ---- 2087-02-03 12:00: voting is open (it opened 02-01 06:00), nominations ended long ago
    $t1 = $at('2087-02-03 12:00:00');
    $preview = $svc->preview($t1);
    $check('preview shows what is due and writes nothing',
        $kinds($preview) === ['nominations_open:phase_passed', 'voting_open'] && $count('anaa_dispatches') === 0);

    $r = $svc->tick($t1);
    $check('the first tick plans, skips and queues', $r['edition'] === 2087 && $r['planned'] === 2 && $r['queued'] === 1 && $r['skipped'] === 1 && $r['staff'] === 0);
    $skipped = $dispatch('nominations_open');
    $check('a skipped message is recorded with its reason and never sent', $skipped && $skipped['status'] === 'skipped' && $skipped['reason'] === 'phase_passed'
        && (int) $one('SELECT COUNT(*) FROM anaa_outbox WHERE dispatch_id = ?', [(int) $skipped['id']]) === 0);

    $open = $dispatch('voting_open');
    $openId = (int) ($open['id'] ?? 0);
    $stmt = $pdo->prepare('SELECT COALESCE(SUM(role = ?), 0) + COALESCE(SUM(email_verified_at IS NOT NULL), 0) FROM users
        WHERE banned_at IS NULL AND deleted_at IS NULL AND (suspended_until IS NULL OR suspended_until <= ?)');
    $stmt->execute(['member', '2087-02-03 12:00:00']);
    $expected = (int) $stmt->fetchColumn();
    $check('the open message is queued (pending) with one row per recipient and channel',
        $open && $open['status'] === 'queued' && $r['outbox_rows'] === $expected && $count('anaa_outbox') === $expected
        && (int) $one("SELECT COUNT(*) FROM anaa_outbox WHERE dispatch_id = ? AND status = 'pending'", [$openId]) === $expected);
    $check('a banned member is not a recipient', $rows($openId, (int) $banned['id'], 'email') + $rows($openId, (int) $banned['id'], 'in_app') === 0);
    $check('a suspended member is not a recipient', $rows($openId, (int) $suspended['id'], 'email') + $rows($openId, (int) $suspended['id'], 'in_app') === 0);
    $check('an unverified member gets the in-app message but no email', $rows($openId, (int) $unverified['id'], 'in_app') === 1 && $rows($openId, (int) $unverified['id'], 'email') === 0);
    $check('a moderator gets the email but no in-app award notification', $rows($openId, (int) $moderator['id'], 'email') === 1 && $rows($openId, (int) $moderator['id'], 'in_app') === 0);
    $check('an admin voter gets the email but no in-app award notification', $rows($openId, (int) $admin2['id'], 'email') === 1 && $rows($openId, (int) $admin2['id'], 'in_app') === 0);
    $voter = (int) $fx['voters'][0]['id'];
    $check('a verified member gets both', $rows($openId, $voter, 'email') === 1 && $rows($openId, $voter, 'in_app') === 1);
    $state = $pdo->query("SELECT last_message_at FROM anaa_comm_state WHERE edition_id = {$editionId} AND stream = 'voting'")->fetchColumn();
    $check('the stream records when its last message went out', $state === '2087-02-03 12:00:00');

    $before = [$count('anaa_dispatches'), $count('anaa_outbox')];
    $r = $svc->tick($t1);
    $check('a second tick at the same time plans nothing and changes nothing', $r['planned'] === 0 && [$count('anaa_dispatches'), $count('anaa_outbox')] === $before);
    $check('claiming a key twice returns null (the unique key is the guard)',
        (new AnaaDispatch($pdo))->claim($editionId, 'voting_open', 'voting_open', 'members', 'queued', null, [], '2087-02-01 06:00:00') === null);
    try {
        (new AnaaOutbox($pdo))->queue($openId, [['user_id' => $voter, 'email' => true, 'in_app' => true]], '2087-02-03 12:00:00');
        $dup = false;
    } catch (PDOException) {
        $dup = true;
    }
    $check('the outbox refuses a second row for the same dispatch, member and channel', $dup && $count('anaa_outbox') === $before[1]);

    // ---- 02-04 01:00: the closing reminder is due (voting closes 02-06 00:00, lead 48 hours)
    $r = $svc->tick($at('2087-02-04 01:00:00'));
    $closingRow = $dispatch('voting_closing:20870206');
    $check('the closing reminder is queued once it is due', $r['planned'] === 1 && $closingRow && $closingRow['status'] === 'queued');
    $check('the stream state moves on',
        $pdo->query("SELECT last_message_at FROM anaa_comm_state WHERE edition_id = {$editionId} AND stream = 'voting'")->fetchColumn() === '2087-02-04 01:00:00');

    // ---- 02-06 01:00: voting has closed and nobody has reviewed it
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM users u WHERE u.role IN ('admin', 'moderator') AND u.banned_at IS NULL AND u.deleted_at IS NULL
        AND u.id NOT IN (SELECT user_id FROM user_preferences WHERE notifications_enabled = 0)");
    $stmt->execute();
    $staffCount = (int) $stmt->fetchColumn();
    $notices = fn (): int => (int) $one("SELECT COUNT(*) FROM notifications WHERE type = 'nomination' AND title = 'Voting has ended: results need review'");
    $r = $svc->tick($at('2087-02-06 01:00:00'));
    $review = $dispatch('review_voting');
    $check('a closed period needing review sends staff one heads-up', $r['staff'] === 1 && $review && $review['status'] === 'completed' && (int) $review['recipients'] === $staffCount && $notices() === $staffCount);
    $svc->tick($at('2087-02-06 02:00:00'));
    $check('the heads-up is sent once per event', $notices() === $staffCount);
    $check('a heads-up never moves the phase or creates results',
        $one('SELECT phase FROM anaa_editions WHERE id = ?', [$editionId]) === 'voting'
        && (int) $one('SELECT COUNT(*) FROM anaa_result_revisions WHERE edition_id = ?', [$editionId]) === 0);

    // ---- Results are admin-only
    $results = ResultsService::make();
    $late = $at('2087-02-07 00:00:00');
    $r = $results->calculate($editionId, $moderator, $late);
    $check('a moderator cannot calculate results (403)', $r['success'] === false && $r['status'] === 403);
    $r = $results->calculateAfterRunoffs($editionId, $moderator, $late);
    $check('a moderator cannot calculate after runoffs (403)', $r['success'] === false && $r['status'] === 403);
    $check('a refused moderator creates no revision', (int) $one('SELECT COUNT(*) FROM anaa_result_revisions WHERE edition_id = ?', [$editionId]) === 0);
    $r = $results->calculate($editionId, $admin2, $late);
    $check('an administrator can calculate results', $r['success'] === true && (int) $one('SELECT COUNT(*) FROM anaa_result_revisions WHERE edition_id = ?', [$editionId]) === 1);

    // ---- Runoff audience
    $catA = $fx['categories']['cm-a'];
    $nomA = $fx['nominees']['cm-a'][0];
    $vote = $pdo->prepare('INSERT INTO anaa_votes (edition_id, category_id, official_nominee_id, user_id, vote_day) VALUES (?, ?, ?, ?, ?)');

    foreach ([0, 1] as $i) {
        $vote->execute([$editionId, $catA, $nomA, (int) $fx['voters'][$i]['id'], '2087-02-02']);
    }

    $audience = new CommsAudience($pdo);
    $originalOnly = [['edition_id' => $editionId, 'category_id' => $catA, 'voter_scope' => 'original_voters']];
    $everyone = [['edition_id' => $editionId, 'category_id' => $catA, 'voter_scope' => 'all_members']];
    $ids = array_column($audience->runoffVoters($originalOnly, $t1), 'user_id');
    sort($ids);
    $check('an original_voters runoff goes only to those who voted in the tied category',
        $ids === [(int) $fx['voters'][0]['id'], (int) $fx['voters'][1]['id']]);
    $check('an all_members runoff goes to every participant', count($audience->runoffVoters($everyone, $t1)) === count($audience->participants($t1)));
    $check('a member is only told about the runoffs they can vote in',
        count($audience->runoffsFor($originalOnly, (int) $fx['voters'][0]['id'])) === 1 && count($audience->runoffsFor($originalOnly, (int) $fx['voters'][2]['id'])) === 0
        && count($audience->runoffsFor($everyone, (int) $fx['voters'][2]['id'])) === 1);
    $check('no runoffs means no recipients', $audience->runoffVoters([], $t1) === []);

    // ================================ The sender ================================
    $pref = new UserPreference($pdo);
    $optedOut = (int) $fx['voters'][1]['id'];
    $banLater = (int) $fx['voters'][2]['id'];
    $pref->save($optedOut, ['notifications_enabled' => false, 'optional_emails_enabled' => false]);
    $pdo->prepare("UPDATE users SET banned_at = '2087-02-04 00:00:00' WHERE id = ?")->execute([$banLater]);

    $mailer = new CommsStubMailer();
    $makeSender = static fn (CommsStubMailer $m, array $limits): CommsSender
        => new CommsSender($pdo, new Mail($m, 'https://animenigeria.ng'), 'https://animenigeria.ng', $limits);
    $capped = $makeSender($mailer, ['daily' => 10, 'reserved' => 4, 'per_run' => 3]);
    $cnt = fn (string $channel, string $status): int => (int) $one('SELECT COUNT(*) FROM anaa_outbox o INNER JOIN anaa_dispatches d ON d.id = o.dispatch_id
        WHERE d.edition_id = ? AND o.channel = ? AND o.status = ?', [$editionId, $channel, $status]);
    $row = fn (string $key, int $userId, string $channel): array|false => $pdo->query('SELECT o.status, o.reason, o.attempts FROM anaa_outbox o
        INNER JOIN anaa_dispatches d ON d.id = o.dispatch_id WHERE d.edition_id = ' . $editionId . ' AND d.dispatch_key = ' . $pdo->quote($key)
        . ' AND o.user_id = ' . $userId . ' AND o.channel = ' . $pdo->quote($channel))->fetch();

    // ---- 02-04 02:00: both messages are still true. Daily 10, reserved 4, so the campaign may send 6 a day, 3 per run.
    $r = $capped->run($at('2087-02-04 02:00:00'));
    $check('the sender stops at the per-run limit', $r['email_sent'] === 3 && count($mailer->sent) === 3);
    $check('the first email is the voting open message with an absolute link',
        str_starts_with($mailer->sent[0]['subject'], 'Anime Nigeria Anime Awards 2087: Voting is open')
        && str_contains($mailer->sent[0]['html'], 'https://animenigeria.ng/member/awards/voting'));
    $check('in-app messages are not capped: every one is delivered in the first run',
        $cnt('in_app', 'pending') === 0 && $r['in_app_sent'] === $cnt('in_app', 'sent') && $r['in_app_sent'] > 0);
    $check('an unverified member received both in-app messages',
        (int) $one("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND type = 'anime_award'", [(int) $unverified['id']]) === 2);
    $check('a moderator received no in-app award notification',
        (int) $one("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND type = 'anime_award'", [(int) $moderator['id']]) === 0);
    $check('a member who opted out of notifications is skipped, not notified',
        ($row('voting_open', $optedOut, 'in_app')['reason'] ?? '') === 'opted_out');
    $check('a member banned since the message was queued is skipped',
        ($row('voting_open', $banLater, 'in_app')['reason'] ?? '') === 'ineligible');

    $r = $capped->run($at('2087-02-04 02:01:00'));
    $check('the second run sends the next batch', $r['email_sent'] === 3);
    $r = $capped->run($at('2087-02-04 02:02:00'));
    $check('once the rolling 24-hour budget is used up nothing more is sent, and nothing is discarded',
        $r['email_sent'] === 0 && $r['budget'] === 0 && $r['deferred'] > 0 && $cnt('email', 'pending') > 0
        && $cnt('email', 'failed') === 0 && count($mailer->sent) === 6);
    $r = $capped->run($at('2087-02-05 02:01:00'));
    $check('as the window rolls on, the carried-over emails go out', $r['email_sent'] === 3 && count($mailer->sent) === 9);

    // ---- A broken SMTP server: retries with backoff, the breaker, and failing after 5 attempts
    $broken = new CommsStubMailer();
    $broken->fail = true;
    $failing = $makeSender($broken, ['daily' => 1000, 'reserved' => 0, 'per_run' => 10]);
    $r = $failing->run($at('2087-02-05 02:30:00'));
    $stillPending = fn (int $attempts): int => (int) $one("SELECT COUNT(*) FROM anaa_outbox o INNER JOIN anaa_dispatches d ON d.id = o.dispatch_id
        WHERE d.edition_id = ? AND o.channel = 'email' AND o.status = 'pending' AND o.attempts = ?", [$editionId, $attempts]);
    $check('three failures in a row stop the run (the breaker) and each row is rescheduled, not failed',
        $r['breaker'] === true && $r['retried'] === 3 && $r['email_sent'] === 0 && $stillPending(1) === 3);

    foreach (['2087-02-05 02:41:00', '2087-02-05 03:12:00', '2087-02-05 05:13:00', '2087-02-05 11:14:00'] as $time) {
        $failing->run($at($time));
    }

    $check('after 5 failed attempts a row is marked failed (and kept)',
        (int) $one("SELECT COUNT(*) FROM anaa_outbox o INNER JOIN anaa_dispatches d ON d.id = o.dispatch_id
            WHERE d.edition_id = ? AND o.channel = 'email' AND o.status = 'failed' AND o.reason = 'send_failed'", [$editionId]) === 3
        && $broken->sent === []);

    // ---- 02-06 12:00: voting has closed, so what is still waiting is no longer true
    $mailer->sent = [];
    $everything = $makeSender($mailer, ['daily' => 1000, 'reserved' => 0, 'per_run' => 1000]);
    $r = $everything->run($at('2087-02-06 12:00:00'));
    $check('messages that are no longer true are skipped as expired, never sent late',
        $r['email_sent'] === 0 && $r['expired'] > 0 && $mailer->sent === [] && $cnt('email', 'pending') === 0);
    $check('a dispatch whose rows are all settled is completed',
        $dispatch('voting_open')['status'] === 'completed' && $dispatch('voting_closing:20870206')['status'] === 'completed');

    // ---- A runoff message goes only to those who can vote in it, and names the categories
    $revision = (int) $pdo->query("SELECT id FROM anaa_result_revisions WHERE edition_id = {$editionId} ORDER BY revision DESC LIMIT 1")->fetchColumn();
    $runoffId = (new AnaaRunoff($pdo))->create(['edition_id' => $editionId, 'category_id' => $catA, 'first_day' => '2087-02-08',
        'last_day' => '2087-02-10', 'opens_at' => '2087-02-08 06:00:00', 'closes_at' => '2087-02-11 00:00:00', 'voter_scope' => 'original_voters',
        'trigger_revision_id' => $revision, 'started_by' => (int) $admin['id'], 'start_reason' => 'Testing the runoff message']);
    $dispatches = new AnaaDispatch($pdo);
    $ridDispatch = (int) $dispatches->claim($editionId, 'runoff_open', 'runoff_open:test', 'members', 'queued', null,
        ['runoff_ids' => [$runoffId]], '2087-02-08 06:00:00');
    $eligible = (int) $fx['voters'][0]['id'];
    $notEligible = (int) $fx['voters'][3]['id'];
    (new AnaaOutbox($pdo))->queue($ridDispatch, [['user_id' => $eligible, 'email' => true, 'in_app' => false],
        ['user_id' => $notEligible, 'email' => true, 'in_app' => false]], '2087-02-08 07:00:00');
    $r = $everything->run($at('2087-02-08 12:00:00'));
    $check('the runoff email goes to the member who voted in the category, naming it',
        count($mailer->sent) === 1 && $mailer->sent[0]['to'] === $fx['voters'][0]['email']
        && str_contains($mailer->sent[0]['subject'], 'A runoff vote is open') && str_contains($mailer->sent[0]['html'], 'CM-A'));
    $check('a member who did not vote in the category is skipped as not eligible', ($row('runoff_open:test', $notEligible, 'email')['reason'] ?? '') === 'not_eligible');

    // ---- Per-row safeguards, with a message that never expires
    $wd = (int) $dispatches->claim($editionId, 'winners_published', 'winners_published:test', 'members', 'queued', null, [], '2087-02-08 06:00:00');
    (new AnaaOutbox($pdo))->queue($wd, [['user_id' => $optedOut, 'email' => true, 'in_app' => false], ['user_id' => $banLater, 'email' => true, 'in_app' => false],
        ['user_id' => (int) $unverified['id'], 'email' => true, 'in_app' => false], ['user_id' => (int) $moderator['id'], 'email' => true, 'in_app' => false]],
        '2087-02-08 07:00:00');
    $mailer->sent = [];
    $everything->run($at('2087-02-08 12:01:00'));
    $check('an email to a member who opted out of optional emails is skipped', ($row('winners_published:test', $optedOut, 'email')['reason'] ?? '') === 'opted_out');
    $check('an email to a member banned since it was queued is skipped', ($row('winners_published:test', $banLater, 'email')['reason'] ?? '') === 'ineligible');
    $check('an email row for an unverified address is never sent', ($row('winners_published:test', (int) $unverified['id'], 'email')['reason'] ?? '') === 'no_verified_email');
    $check('eligible staff do receive the campaign email', ($row('winners_published:test', (int) $moderator['id'], 'email')['status'] ?? '') === 'sent'
        && count($mailer->sent) === 1 && str_contains($mailer->sent[0]['subject'], 'The winners are in'));

    // ---- Voiding a runoff creates a revision, so only administrators may
    $void = RunoffService::make()->prepareReview($editionId, $moderator, ['decision' => 'void', 'category' => 'cm-a', 'reason' => 'Testing the rule', 'revision' => 1], $late);
    $check('a moderator cannot void a runoff', ($void['reason'] ?? '') === 'forbidden');

    // ---- The template escapes everything
    $html = AwardCampaign::render('A<b>', '<script>x</script>', ['Tom & Jerry'], 'Go', 'https://a.test/?a=1&b=2');
    $check('the email template escapes every value', !str_contains($html, '<script>') && !str_contains($html, 'A<b>')
        && str_contains($html, 'Tom &amp; Jerry') && str_contains($html, 'href="https://a.test/?a=1&amp;b=2"'));
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

$left = (int) $pdo->query('SELECT COUNT(*) FROM anaa_editions WHERE award_year = 2087')->fetchColumn()
    + (int) $pdo->query("SELECT COUNT(*) FROM users WHERE email LIKE '%@anaa-comms.invalid'")->fetchColumn();
$check('everything was rolled back', $left === 0);

echo PHP_EOL . "Passed: {$pass}, Failed: {$fail}" . PHP_EOL;
exit($fail === 0 ? 0 : 1);