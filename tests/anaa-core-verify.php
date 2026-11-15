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

use App\Database\Database;
use App\Services\Awards\DailyWindow;
use App\Services\Awards\EditionService;
use App\Services\Awards\PhaseService;
use App\Services\Awards\PhaseStatus;

$pass = 0;
$fail = 0;

$check = function (string $name, bool $ok) use (&$pass, &$fail): void {
    $ok ? $pass++ : $fail++;
    fwrite($ok ? STDOUT : STDERR, ($ok ? '  PASS  ' : '  FAIL  ') . $name . PHP_EOL);
};

$pdo = Database::connection();
$actor = $pdo->query("SELECT * FROM users WHERE role IN ('admin', 'moderator')
    AND banned_at IS NULL AND deleted_at IS NULL ORDER BY id LIMIT 1")->fetch();

if (!$actor) {
    fwrite(STDERR, "Needs at least one admin or moderator account in users.\n");
    exit(1);
}

$member = ['id' => 1, 'role' => 'member'];
$years = [2091, 2092, 2093, 2094];

// ---- Pure status derivation ---------------------------------------------------------------
$w = ['opens_at' => '2026-11-10 06:00:00', 'closes_at' => '2026-11-13 00:00:00',
    'closed_early_at' => null, 'review_confirmed_at' => null];
$at = static fn (string $now): DateTimeImmutable => DailyWindow::parse($now);
$status = static fn (string $phase, ?array $window, string $now): string => PhaseStatus::derive($phase, $window, $at($now))['status'];

$check('coming soon is scheduled', $status('coming_soon', null, '2026-11-11 10:00:00') === 'scheduled');
$check('nominations before the period is scheduled', $status('nominations', $w, '2026-11-09 10:00:00') === 'scheduled');
$check('nominations inside the period is active', $status('nominations', $w, '2026-11-11 10:00:00') === 'active');
$check('between daily windows is still active (not review)', $status('nominations', $w, '2026-11-11 02:00:00') === 'active');
$check('past the close without review is awaiting_review', $status('nominations', $w, '2026-11-13 00:00:00') === 'awaiting_review');
$check('closed with review confirmed is ready_for_transition',
    $status('voting', $w + ['review_confirmed_at' => '2026-11-14 09:00:00'], '2026-11-14 10:00:00') === 'ready_for_transition'
    || $status('voting', ['review_confirmed_at' => '2026-11-14 09:00:00'] + $w, '2026-11-14 10:00:00') === 'ready_for_transition');
$check('a deadline never advances the phase: the phase stays nominations',
    PhaseStatus::derive('nominations', $w, $at('2026-12-31 10:00:00'))['status'] === 'awaiting_review');
$check('early close brings the review forward',
    $status('nominations', ['closed_early_at' => '2026-11-11 12:00:00'] + $w, '2026-11-11 12:00:00') === 'awaiting_review');
$check('winners is published', $status('winners', null, '2026-11-20 10:00:00') === 'published');
$check('archived is archived', $status('archived', null, '2026-11-20 10:00:00') === 'archived');
$check('a missing window is scheduled', $status('voting', null, '2026-11-11 10:00:00') === 'scheduled');

// ---- Database-backed checks, all rolled back ------------------------------------------------
$base = DailyWindow::now()->setTime(0, 0);
$d = static fn (int $n): string => $base->modify(($n >= 0 ? '+' : '') . $n . ' days')->format('Y-m-d');
$audit = function (string $action, int $id) use ($pdo): int {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM admin_audit_logs WHERE action = ? AND resource_id = ?');
    $stmt->execute([$action, (string) $id]);
    return (int) $stmt->fetchColumn();
};
$sql = function (string $statement, array $params = []) use ($pdo): void {
    $pdo->prepare($statement)->execute($params);
};

$pdo->beginTransaction();

try {
    $e = EditionService::make();
    $p = PhaseService::make();
    $hadActive = (int) $pdo->query('SELECT COUNT(*) FROM anaa_editions WHERE is_active = 1')->fetchColumn() > 0;

    // Creation and permissions
    $denied = $e->create(['award_year' => 2095], $member);
    $check('a member cannot create an edition (403)', $denied['success'] === false && $denied['status'] === 403);

    $r = $e->create(['award_year' => 2091], $actor);
    $a = $r['edition'] ?? [];
    $aId = (int) ($a['id'] ?? 0);
    $check('an edition is created', $r['success'] === true && $aId > 0);
    $check('the first edition becomes active only when none is active', ($a['is_active'] ?? null) === !$hadActive);
    $check('new editions start in coming_soon / scheduled / not read-only',
        $a['phase'] === 'coming_soon' && $a['status'] === 'scheduled' && $a['read_only'] === false);
    $check('config defaults', $a['defaults']['shortlist_size'] === 15 && $a['defaults']['official_limit'] === 5
        && $a['reminder_lead_hours'] === 48 && $a['periodic_email_days'] === 5);
    $check('runoff defaults are prefilled but not yet confirmed',
        $a['runoff']['voter_scope'] === 'all_members' && $a['runoff']['duration_days'] === 3
        && $a['runoff']['fallback_method'] === 'admin_selection' && $a['runoff']['confirmed'] === false);
    $check('creation is audited', $audit('anaa.edition.created', $aId) === 1);

    $dup = $e->create(['award_year' => 2091], $actor);
    $check('a duplicate year is rejected', $dup['success'] === false && isset($dup['errors']['award_year']));
    $bad = $e->create(['award_year' => 1999], $actor);
    $check('an out-of-range year is rejected', $bad['success'] === false && isset($bad['errors']['award_year']));
    $none = $e->create([], $actor);
    $check('the year is required', $none['success'] === false && isset($none['errors']['award_year']));

    $r = $e->create(['award_year' => 2092], $actor);
    $bId = (int) ($r['edition']['id'] ?? 0);
    $check('a second edition is created inactive', $r['success'] === true && $r['edition']['is_active'] === false);

    // Single active edition
    $conflict = $e->activate($bId, $actor);
    $check('activating while another edition is active is refused (409)',
        $conflict['success'] === false && $conflict['status'] === 409);
    $activeId = (int) $pdo->query('SELECT id FROM anaa_editions WHERE is_active = 1')->fetchColumn();
    $again = $e->activate($activeId, $actor);
    $check('activating the active edition again is harmless', $again['success'] === true);
    $check('exactly one active edition', (int) $pdo->query('SELECT COUNT(*) FROM anaa_editions WHERE is_active = 1')->fetchColumn() === 1);
    $check('no edition stores 0 in is_active', (int) $pdo->query('SELECT COUNT(*) FROM anaa_editions WHERE is_active = 0')->fetchColumn() === 0);

    try {
        $pdo->exec('INSERT INTO anaa_editions (award_year, is_active) VALUES (2096, 1)');
        $rejected = false;
    } catch (PDOException) {
        $rejected = true;
    }

    $check('the database itself refuses a second active edition', $rejected);

    // Edition settings
    $r = $e->update($aId, ['description' => 'A test edition description.',
        'eligibility_start' => '2025-01-01', 'eligibility_end' => '2025-12-31'], $actor);
    $check('settings are saved', $r['success'] === true && $r['edition']['eligibility']['start'] === '2025-01-01'
        && $r['edition']['description'] === 'A test edition description.');
    $check('the change is audited once', $audit('anaa.edition.updated', $aId) === 1);

    $r = $e->update($aId, ['description' => 'A test edition description.'], $actor);
    $check('an unchanged save reports no changes and writes no audit row',
        $r['success'] === true && ($r['message'] ?? '') === 'No changes to save.' && $audit('anaa.edition.updated', $aId) === 1);

    $r = $e->update($aId, ['eligibility_end' => '2024-12-31'], $actor);
    $check('an end date before the start date is rejected', $r['success'] === false && isset($r['errors']['eligibility_end']));
    $r = $e->update($aId, ['default_official_limit' => 20], $actor);
    $check('official nominees above the shortlist size are rejected', $r['success'] === false && isset($r['errors']['default_official_limit']));
    $r = $e->update($aId, ['periodic_email_days' => 3], $actor);
    $check('the periodic email cadence must be 4 or 5 days', $r['success'] === false && isset($r['errors']['periodic_email_days']));
    $r = $e->update($aId, ['award_year' => 2092], $actor);
    $check('changing to a year that exists is rejected', $r['success'] === false && isset($r['errors']['award_year']));
    $r = $e->update($aId, ['hero_image' => 'https://example.com/x.png'], $actor);
    $check('a remote hero image is rejected', $r['success'] === false && isset($r['errors']['hero_image']));

    // Runoff rules
    $r = $e->saveRunoff($aId, ['voter_scope' => 'everyone', 'duration_days' => 3, 'fallback_method' => 'admin_selection'], $actor);
    $check('an unknown voter scope is rejected', $r['success'] === false && isset($r['errors']['voter_scope']));
    $r = $e->saveRunoff($aId, ['voter_scope' => 'all_members', 'duration_days' => 15, 'fallback_method' => 'admin_selection'], $actor);
    $check('a runoff longer than 14 days is rejected', $r['success'] === false && isset($r['errors']['duration_days']));
    $r = $e->saveRunoff($aId, ['voter_scope' => 'all_members', 'duration_days' => 3, 'fallback_method' => 'coin_flip'], $actor);
    $check('an unknown fallback is rejected', $r['success'] === false && isset($r['errors']['fallback_method']));
    $r = $e->saveRunoff($aId, ['voter_scope' => 'original_voters', 'duration_days' => 7, 'fallback_method' => 'admin_selection'], $actor);
    $check('valid runoff rules are saved and confirmed', $r['success'] === true
        && $r['edition']['runoff']['voter_scope'] === 'original_voters' && $r['edition']['runoff']['duration_days'] === 7
        && $r['edition']['runoff']['confirmed'] === true);
    $check('runoff configuration is audited', $audit('anaa.edition.runoff_configured', $aId) === 1);

    // Participation periods
    $r = $p->saveWindow($aId, 'nominations', ['first_day' => $d(10), 'last_day' => $d(14)], $actor);
    $check('a nominations period is saved', $r['success'] === true);
    $row = $pdo->query("SELECT * FROM anaa_phase_windows WHERE edition_id = {$aId} AND phase = 'nominations'")->fetch();
    $check('stored instants are first day 06:00 UTC and last day + 1 at 00:00 UTC',
        $row['opens_at'] === $d(10) . ' 06:00:00' && $row['closes_at'] === $d(15) . ' 00:00:00');

    $r = $p->saveWindow($aId, 'nominations', ['first_day' => $d(-1), 'last_day' => $d(14)], $actor);
    $check('a first day in the past is rejected', $r['success'] === false && isset($r['errors']['first_day']));
    $r = $p->saveWindow($aId, 'nominations', ['first_day' => $d(12), 'last_day' => $d(11)], $actor);
    $check('a last day before the first day is rejected', $r['success'] === false && isset($r['errors']['last_day']));
    $r = $p->saveWindow($aId, 'voting', ['first_day' => $d(14), 'last_day' => $d(16)], $actor);
    $check('voting cannot open before nominations close', $r['success'] === false && isset($r['errors']['first_day']));
    $r = $p->saveWindow($aId, 'voting', ['first_day' => $d(20), 'last_day' => $d(20 + 200)], $actor);
    $check('a period longer than 180 days is rejected', $r['success'] === false && isset($r['errors']['last_day']));
    $r = $p->saveWindow($aId, 'voting', ['first_day' => $d(20), 'last_day' => $d(25)], $actor);
    $check('a voting period is saved', $r['success'] === true);
    $r = $p->saveWindow($aId, 'nominations', ['first_day' => $d(10), 'last_day' => $d(21)], $actor);
    $check('nominations cannot run into the voting period', $r['success'] === false && isset($r['errors']['last_day']));
    $r = $p->saveWindow($aId, 'nominations', ['first_day' => $d(9), 'last_day' => $d(14)], $actor);
    $check('an unopened period can still be moved', $r['success'] === true);
    $r = $p->saveWindow($aId, 'bogus', ['first_day' => $d(9), 'last_day' => $d(14)], $actor);
    $check('an unknown period is a 404', $r['success'] === false && $r['status'] === 404);
    $r = $p->saveWindow($aId, 'nominations', ['first_day' => $d(9), 'last_day' => $d(14)], $member);
    $check('a member cannot change periods (403)', $r['success'] === false && $r['status'] === 403);
    $check('period changes are audited', $audit('anaa.window.updated', $aId) === 3);

    // A period that has opened: first day fixed, extend only
    $sql("UPDATE anaa_phase_windows SET first_day = ?, opens_at = ? WHERE edition_id = ? AND phase = 'nominations'",
        [$d(-1), $d(-1) . ' 06:00:00', $aId]);
    $r = $p->saveWindow($aId, 'nominations', ['first_day' => $d(0), 'last_day' => $d(14)], $actor);
    $check('the first day of an open period cannot change', $r['success'] === false && isset($r['errors']['first_day']));
    $r = $p->saveWindow($aId, 'nominations', ['first_day' => $d(-1), 'last_day' => $d(13)], $actor);
    $check('an open period cannot be shortened', $r['success'] === false && isset($r['errors']['last_day']));
    $r = $p->saveWindow($aId, 'nominations', ['first_day' => $d(-1), 'last_day' => $d(16)], $actor);
    $row = $pdo->query("SELECT closes_at FROM anaa_phase_windows WHERE edition_id = {$aId} AND phase = 'nominations'")->fetch();
    $check('an open period can be extended', $r['success'] === true && $row['closes_at'] === $d(17) . ' 00:00:00');

    // Status through the service (the phase itself only changes by a person, here by SQL for the test)
    $sql("UPDATE anaa_editions SET phase = 'nominations' WHERE id = ?", [$aId]);
    $check('an open period reports active', $e->get($aId)['status'] === 'active');
    $sql("UPDATE anaa_phase_windows SET closes_at = ? WHERE edition_id = ? AND phase = 'nominations'",
        [DailyWindow::now()->modify('-1 hour')->format(DailyWindow::DATETIME_FORMAT), $aId]);
    $got = $e->get($aId);
    $check('past the deadline the phase stays nominations and reports awaiting_review',
        $got['phase'] === 'nominations' && $got['status'] === 'awaiting_review' && $got['window']['period'] === 'closed');
    $r = $p->saveWindow($aId, 'nominations', ['first_day' => $d(-1), 'last_day' => $d(16)], $actor);
    $check('a closed period is locked (409)', $r['success'] === false && $r['status'] === 409);
    $sql("UPDATE anaa_phase_windows SET review_confirmed_at = ? WHERE edition_id = ? AND phase = 'nominations'",
        [DailyWindow::now()->format(DailyWindow::DATETIME_FORMAT), $aId]);
    $check('a confirmed review reports ready_for_transition', $e->get($aId)['status'] === 'ready_for_transition');

    // Read-only editions
    $cId = (int) $e->create(['award_year' => 2093], $actor)['edition']['id'];
    $sql("UPDATE anaa_editions SET phase = 'winners' WHERE id = ?", [$cId]);
    $r = $e->update($cId, ['description' => 'Changed'], $actor);
    $check('a winners-phase edition cannot be edited (409)', $r['success'] === false && $r['status'] === 409);
    $r = $e->saveRunoff($cId, ['voter_scope' => 'all_members', 'duration_days' => 3, 'fallback_method' => 'admin_selection'], $actor);
    $check('a winners-phase edition cannot change runoff rules (409)', $r['success'] === false && $r['status'] === 409);
    $r = $p->saveWindow($cId, 'voting', ['first_day' => $d(30), 'last_day' => $d(31)], $actor);
    $check('a winners-phase edition cannot change periods (409)', $r['success'] === false && $r['status'] === 409);
    $check('a winners-phase edition reports published and read_only',
        $e->get($cId)['status'] === 'published' && $e->get($cId)['read_only'] === true);
    $sql("UPDATE anaa_editions SET phase = 'archived', archived_at = ?, is_active = NULL WHERE id = ?",
        [DailyWindow::now()->format(DailyWindow::DATETIME_FORMAT), $cId]);
    $r = $e->activate($cId, $actor);
    $check('an archived edition cannot be activated (409)', $r['success'] === false && $r['status'] === 409);

    // Locks after nominations start
    $dId = (int) $e->create(['award_year' => 2094], $actor)['edition']['id'];
    $sql("UPDATE anaa_editions SET phase = 'nominations' WHERE id = ?", [$dId]);
    $r = $e->update($dId, ['award_year' => 2097], $actor);
    $check('the year is locked once nominations are running', $r['success'] === false && isset($r['errors']['award_year']));
    $r = $e->update($dId, ['eligibility_start' => '2025-01-01'], $actor);
    $check('eligibility dates are locked once nominations are running', $r['success'] === false && isset($r['errors']['eligibility_start']));
    $r = $e->update($dId, ['description' => 'Still editable', 'reminder_lead_hours' => 24], $actor);
    $check('copy and reminder lead time stay editable', $r['success'] === true);
    $r = $e->saveRunoff($dId, ['voter_scope' => 'all_members', 'duration_days' => 3, 'fallback_method' => 'admin_selection'], $actor);
    $check('runoff rules are still editable during nominations', $r['success'] === true);
    $sql("UPDATE anaa_editions SET phase = 'voting' WHERE id = ?", [$dId]);
    $r = $e->saveRunoff($dId, ['voter_scope' => 'all_members', 'duration_days' => 3, 'fallback_method' => 'admin_selection'], $actor);
    $check('runoff rules lock when voting begins (409)', $r['success'] === false && $r['status'] === 409);

    // Listing
    $listed = array_column($e->list(), 'award_year');
    $sorted = $listed;
    rsort($sorted);
    $check('list() returns newest year first and includes the test editions',
        $listed === $sorted && count(array_intersect($years, $listed)) === 4);
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

$left = (int) $pdo->query('SELECT COUNT(*) FROM anaa_editions WHERE award_year BETWEEN 2091 AND 2094')->fetchColumn();
$check('everything was rolled back', $left === 0);

echo PHP_EOL . "Passed: {$pass}, Failed: {$fail}" . PHP_EOL;
exit($fail === 0 ? 0 : 1);