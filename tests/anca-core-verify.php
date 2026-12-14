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
use App\Services\Anca\AncaAccess;
use App\Services\Anca\AncaCategoryService;
use App\Services\Anca\AncaEditionService;
use App\Services\Anca\AncaPhase;
use App\Services\Anca\AncaWindow;
use App\Services\Awards\DailyWindow;

$pass = 0;
$fail = 0;

$check = function (string $name, bool $ok) use (&$pass, &$fail): void {
    $ok ? $pass++ : $fail++;
    fwrite($ok ? STDOUT : STDERR, ($ok ? '  PASS  ' : '  FAIL  ') . $name . PHP_EOL);
};
$failed = static fn (array $r, int $status): bool => $r['success'] === false && $r['status'] === $status;
$field = static fn (array $r, string $key): bool => $r['success'] === false && isset($r['errors'][$key]);

$pdo = Database::connection();
$admin = $pdo->query("SELECT * FROM users WHERE role = 'admin' AND banned_at IS NULL AND deleted_at IS NULL
    ORDER BY id LIMIT 1")->fetch();

if (!$admin) {
    fwrite(STDERR, "Needs at least one admin account in users.\n");
    exit(1);
}

$moderator = ['id' => (int) $admin['id'], 'role' => 'moderator'];
$member = ['id' => (int) $admin['id'], 'role' => 'member'];

// ---- Pure rules ------------------------------------------------------------------------------
$at = static fn (string $now): DateTimeImmutable => DailyWindow::parse($now);
$period = ['kind' => 'nominations', 'opens_at' => '2026-11-10 06:00:00', 'closes_at' => '2026-11-13 00:00:00',
    'closed_early_at' => null];

$check('phase order: nominations leads to review', AncaPhase::next('nominations') === 'nomination_review');
$check('phase order: voting leads to results review', AncaPhase::next('voting') === 'results_review');
$check('winners is read-only', AncaPhase::isReadOnly('winners') && !AncaPhase::isReadOnly('voting'));
$check('before opening, nominations are scheduled',
    AncaWindow::state($period, $at('2026-11-10 05:00:00'))['period'] === 'scheduled');
$check('nominations stay open overnight',
    AncaWindow::state($period, $at('2026-11-11 02:00:00'))['accepting'] === true);
$check('nominations close at the deadline',
    AncaWindow::state($period, $at('2026-11-13 00:00:00'))['period'] === 'closed');
$check('an early close is respected', AncaWindow::state(['closed_early_at' => '2026-11-11 12:00:00'] + $period,
    $at('2026-11-11 13:00:00'))['period'] === 'closed');
$check('voting keeps the daily window',
    AncaWindow::state(['kind' => 'voting'] + $period, $at('2026-11-11 02:00:00'))['accepting'] === false);
$check('moderators can view', AncaAccess::allows($moderator, AncaAccess::VIEW));
$check('moderators cannot manage setup', !AncaAccess::allows($moderator, AncaAccess::SETUP));
$check('members cannot view', !AncaAccess::allows($member, AncaAccess::VIEW));

// ---- Database-backed checks, all rolled back -------------------------------------------------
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
$count = static fn (): int => (int) $pdo->query('SELECT COUNT(*) FROM anca_editions')->fetchColumn();
$before = $count();

$pdo->beginTransaction();

try {
    // Only inside this transaction, so an existing edition does not block the test.
    $pdo->exec("UPDATE anca_editions SET phase = 'archived', is_active = NULL");

    $e = AncaEditionService::make();
    $c = AncaCategoryService::make();

    // ---- Editions ----
    $check('a member cannot create an edition (403)', $failed($e->create(['award_year' => 2091], $member), 403));
    $check('a moderator cannot create an edition (403)', $failed($e->create(['award_year' => 2091], $moderator), 403));
    $check('the year is required', $field($e->create([], $admin), 'award_year'));
    $check('an out-of-range year is rejected', $field($e->create(['award_year' => 1999], $admin), 'award_year'));

    $r = $e->create(['award_year' => 2091], $admin);
    $aId = (int) ($r['edition']['id'] ?? 0);
    $check('an edition is created, active, in coming soon', $r['success'] === true
        && $r['edition']['is_active'] === true && $r['edition']['phase'] === 'coming_soon');
    $check('creation is audited', $audit('anca.edition.created', $aId) === 1);
    $check('a duplicate year is rejected', $field($e->create(['award_year' => 2091], $admin), 'award_year'));
    $check('a second edition needs the first archived (409)', $failed($e->create(['award_year' => 2092], $admin), 409));

    try {
        $pdo->exec('INSERT INTO anca_editions (award_year, is_active) VALUES (2096, 1)');
        $refused = false;
    } catch (PDOException) {
        $refused = true;
    }
    $check('the database itself refuses a second active edition', $refused);

    $r = $e->update($aId, ['description' => 'Test edition.'], $admin);
    $check('settings are saved', $r['success'] === true && $r['edition']['description'] === 'Test edition.');
    $e->update($aId, ['description' => 'Test edition.'], $admin);
    $check('an unchanged save writes no audit row', $audit('anca.edition.updated', $aId) === 1);
    $check('a past announcement date is rejected',
        $field($e->update($aId, ['winners_announce_on' => $d(-1)], $admin), 'winners_announce_on'));
    $check('a moderator cannot edit the edition (403)', $failed($e->update($aId, ['description' => 'x'], $moderator), 403));

    $r = $e->checklist($aId);
    $check('the checklist is not ready yet', $r['success'] === true && $r['ready'] === false);
    $check('nominations cannot start yet (422)', $failed($e->startNominations($aId, $admin), 422));

    // ---- Periods ----
    $r = $e->savePeriod($aId, 'nominations', ['first_day' => $d(10), 'last_day' => $d(14)], $admin);
    $check('a nominations period is saved with the right instants', $r['success'] === true
        && $r['period']['opens_at'] === $d(10) . 'T06:00:00Z' && $r['period']['closes_at'] === $d(15) . 'T00:00:00Z');
    $check('a first day in the past is rejected',
        $field($e->savePeriod($aId, 'nominations', ['first_day' => $d(-1), 'last_day' => $d(14)], $admin), 'first_day'));
    $check('voting cannot open before nominations close',
        $field($e->savePeriod($aId, 'voting', ['first_day' => $d(14), 'last_day' => $d(16)], $admin), 'first_day'));
    $check('a voting period is saved',
        $e->savePeriod($aId, 'voting', ['first_day' => $d(20), 'last_day' => $d(25)], $admin)['success'] === true);
    $check('nominations cannot run into voting',
        $field($e->savePeriod($aId, 'nominations', ['first_day' => $d(10), 'last_day' => $d(21)], $admin), 'last_day'));
    $check('an unknown period is a 404',
        $failed($e->savePeriod($aId, 'bogus', ['first_day' => $d(9), 'last_day' => $d(14)], $admin), 404));
    $check('a moderator cannot change periods (403)',
        $failed($e->savePeriod($aId, 'nominations', ['first_day' => $d(9), 'last_day' => $d(14)], $moderator), 403));
    $check('period changes are audited', $audit('anca.period.updated', $aId) === 2);

    // ---- Categories ----
    $check('eligibility is required', $field($c->create($aId, ['name' => 'No Rule'], $admin), 'eligibility'));
    $check('an unknown accent is rejected',
        $field($c->create($aId, ['name' => 'Bad Accent', 'eligibility' => 'staff', 'accent' => 'pink'], $admin), 'accent'));

    $r = $c->create($aId, ['name' => 'Most Active Member', 'eligibility' => 'all_members'], $admin);
    $one = (int) ($r['category']['id'] ?? 0);
    $check('a category is created with a slug and defaults', $r['success'] === true
        && $r['category']['slug'] === 'most-active-member' && $r['category']['accent'] === 'gold');

    $r = $c->create($aId, ['name' => 'Best Moderator', 'eligibility' => 'staff', 'accent' => 'teal'], $admin);
    $two = (int) ($r['category']['id'] ?? 0);
    $check('a staff category is created second', $r['success'] === true && $r['category']['position'] === 2);
    $check('a duplicate slug is rejected',
        $field($c->create($aId, ['name' => 'Most Active Member', 'eligibility' => 'staff'], $admin), 'slug'));
    $check('categories are reordered', $c->reorder($aId, [$two, $one], $admin)['success'] === true
        && array_column($c->list($aId)['items'], 'id') === [$two, $one]);
    $check('an incomplete order is refused (409)', $failed($c->reorder($aId, [$one], $admin), 409));

    $check('a moderator cannot create a category (403)',
        $failed($c->create($aId, ['name' => 'Nope', 'eligibility' => 'staff'], $moderator), 403));
    $check('a moderator cannot edit a category (403)', $failed($c->update($one, ['name' => 'Nope'], $moderator), 403));
    $check('a moderator cannot delete a category (403)', $failed($c->delete($one, $moderator), 403));
    $check('a moderator cannot reorder (403)', $failed($c->reorder($aId, [$one, $two], $moderator), 403));

    $temp = (int) $c->create($aId, ['name' => 'Temporary', 'eligibility' => 'all_members'], $admin)['category']['id'];
    $check('a category can be deleted before nominations', $c->delete($temp, $admin)['success'] === true);

    // ---- Start nominations ----
    $check('the checklist is ready', $e->checklist($aId)['ready'] === true);
    $check('a moderator cannot start nominations (403)', $failed($e->startNominations($aId, $moderator), 403));
    $r = $e->startNominations($aId, $admin);
    $check('nominations start', $r['success'] === true && $e->get($aId)['phase'] === 'nominations');
    $check('the transition is audited', $audit('anca.phase.transitioned', $aId) === 1);
    $check('starting twice is refused (409)', $failed($e->startNominations($aId, $admin), 409));

    // ---- Locks after the start ----
    $check('no new categories (409)',
        $failed($c->create($aId, ['name' => 'Late', 'eligibility' => 'staff'], $admin), 409));
    $check('no category deletion (409)', $failed($c->delete($one, $admin), 409));
    $check('eligibility is locked', $field($c->update($one, ['eligibility' => 'staff'], $admin), 'eligibility'));
    $check('the active flag is locked', $field($c->update($one, ['is_active' => false], $admin), 'is_active'));
    $check('the name stays editable', $c->update($one, ['name' => 'Most Active'], $admin)['success'] === true);
    $check('the year is locked', $field($e->update($aId, ['award_year' => 2097], $admin), 'award_year'));

    // ---- An open period ----
    $sql("UPDATE anca_periods SET first_day = ?, opens_at = ? WHERE edition_id = ? AND kind = 'nominations'",
        [$d(-1), $d(-1) . ' 06:00:00', $aId]);
    $check('the first day of an open period cannot change',
        $field($e->savePeriod($aId, 'nominations', ['first_day' => $d(0), 'last_day' => $d(14)], $admin), 'first_day'));
    $check('an open period cannot be shortened',
        $field($e->savePeriod($aId, 'nominations', ['first_day' => $d(-1), 'last_day' => $d(13)], $admin), 'last_day'));
    $check('an open period can be extended',
        $e->savePeriod($aId, 'nominations', ['first_day' => $d(-1), 'last_day' => $d(16)], $admin)['success'] === true);

    // ---- A closed period never moves the phase ----
    $sql("UPDATE anca_periods SET closes_at = ? WHERE edition_id = ? AND kind = 'nominations'",
        [DailyWindow::now()->modify('-1 hour')->format(DailyWindow::DATETIME_FORMAT), $aId]);
    $got = $e->get($aId);
    $check('past the deadline the phase is still nominations',
        $got['phase'] === 'nominations' && $got['periods']['nominations']['state']['period'] === 'closed');
    $check('a closed period is locked (409)',
        $failed($e->savePeriod($aId, 'nominations', ['first_day' => $d(-1), 'last_day' => $d(16)], $admin), 409));

    // ---- Read-only and archived ----
    $sql("UPDATE anca_editions SET phase = 'winners' WHERE id = ?", [$aId]);
    $check('a winners edition cannot be edited (409)', $failed($e->update($aId, ['description' => 'x'], $admin), 409));
    $check('a winners edition cannot change periods (409)',
        $failed($e->savePeriod($aId, 'voting', ['first_day' => $d(20), 'last_day' => $d(26)], $admin), 409));
    $check('a winners edition cannot change categories (409)', $failed($c->update($one, ['name' => 'x y'], $admin), 409));

    $sql("UPDATE anca_editions SET phase = 'archived', is_active = NULL WHERE id = ?", [$aId]);
    $check('a new edition can follow an archived one', $e->create(['award_year' => 2092], $admin)['success'] === true);
    $years = array_column($e->list(), 'award_year');
    $sorted = $years;
    rsort($sorted);
    $check('editions are listed newest first', $years === $sorted);
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

$check('everything was rolled back', $count() === $before);

echo PHP_EOL . "Passed: {$pass}, Failed: {$fail}" . PHP_EOL;
exit($fail === 0 ? 0 : 1);