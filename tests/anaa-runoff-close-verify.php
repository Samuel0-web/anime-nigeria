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
use App\Services\AuditService;
use App\Services\Awards\AwardsException;
use App\Services\Awards\DailyWindow;
use App\Services\Awards\ResultsService;
use App\Services\Awards\RunoffService;
use App\Services\Awards\VotingService;
use App\Services\StepUpService;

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

$sql = function (string $statement, array $params = []) use ($pdo): void {
    $pdo->prepare($statement)->execute($params);
};
$one = function (string $statement, array $params = []) use ($pdo): mixed {
    $stmt = $pdo->prepare($statement);
    $stmt->execute($params);
    return $stmt->fetchColumn();
};
$at = static fn (string $time): DateTimeImmutable => DailyWindow::parse($time);
$audit = fn (string $action, int $id): int => (int) $one('SELECT COUNT(*) FROM admin_audit_logs WHERE action = ? AND resource_id = ?', [$action, (string) $id]);
$has = static fn (array $prepared, string $key): bool => isset($prepared['errors'][$key]);
$member = ['id' => 1, 'role' => 'member'];
$reason = 'Closing the runoff early after a problem.';

// ---- Registration -----------------------------------------------------------------------------------
$stepUp = StepUpService::make();
$scope = fn (string $role): ?array => $stepUp->scope('anaa.runoffs.close', ['role' => $role]);
$check('step-up scope anaa.runoffs.close: admins and moderators only, flagged for the Anime Awards notice',
    $scope('moderator') !== null && $scope('admin') !== null && $scope('member') === null && ($scope('admin')['notice'] ?? '') === 'award');

foreach (['anaa.runoff.closed_early', 'anaa.runoffs.closed_early_all'] as $action) {
    $definition = AuditService::actions()['actions'][$action] ?? null;
    $check("audit action {$action} is registered on the edition and allows a reason",
        $definition !== null && $definition['resource'] === 'anaa_edition' && in_array('reason', $definition['metadata'], true));
}

$check('the closed_early_reason column exists on anaa_runoffs',
    (int) $one("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'anaa_runoffs' AND COLUMN_NAME = 'closed_early_reason'") === 1);

$pdo->beginTransaction();

try {
    $sql('UPDATE anaa_editions SET is_active = NULL WHERE is_active = 1');
    $v = VotingService::make();
    $rs = ResultsService::make();
    $rn = RunoffService::make();

    // Builds an edition with both categories tied after voting, and a runoff started in each.
    $build = function (int $year, string $prefix) use ($pdo, $actor, $at, $v, $rs, $rn): array {
        $fx = anaaVotingFixture($pdo, $actor, $year, 5, 'anaa-rc.invalid', $prefix);
        [$a, $b] = array_keys($fx['categories']);
        $day = $at("{$year}-02-01 10:00:00");
        $v->submit($fx['voters'][0], [$a => $fx['nominees'][$a][0], $b => $fx['nominees'][$b][0]], $day);
        $v->submit($fx['voters'][1], [$a => $fx['nominees'][$a][1], $b => $fx['nominees'][$b][1]], $day);
        $closed = $at("{$year}-02-06 12:00:00");
        $rs->calculate($fx['edition_id'], $actor, $closed);
        $prepared = $rn->prepareStart($fx['edition_id'], $actor, ['reason' => 'Both categories finished tied for first.', 'revision' => 1], $closed);
        $rn->commitStart($prepared['context'], $actor, $closed);

        return $fx + ['a' => $a, 'b' => $b];
    };

    // ======================================================================================
    // Scenario 1: close one category, then the bulk action closes only what is still open
    // ======================================================================================
    $s = $build(2094, 'zz-rc1');
    $ed = $s['edition_id'];
    [$a, $b] = [$s['a'], $s['b']];
    $catA = $s['categories'][$a];
    $nomA = $s['nominees'][$a];
    $nomB = $s['nominees'][$b];
    $voters = $s['voters'];
    $scheduled = $at('2094-02-06 12:00:00');
    $running = $at('2094-02-07 10:00:00');
    $close = ['category' => $a, 'reason' => $reason];
    $row = fn (string $slug): array => $pdo->query("SELECT * FROM anaa_runoffs WHERE category_id = " . (int) $s['categories'][$slug])->fetch();

    $r = $rn->prepareCloseEarly($ed, $actor, $close, $scheduled);
    $check('a runoff that has not opened yet cannot be closed early', $has($r, 'edition') && str_contains($r['errors']['edition'], 'not opened'));
    $r = $rn->prepareCloseAllEarly($ed, $actor, ['reason' => $reason], $scheduled);
    $check('and the bulk action finds nothing open before they open', $has($r, 'edition'));
    $r = $rn->prepareCloseEarly($ed, $member, $close, $running);
    $check('a member cannot close a runoff', $has($r, 'permission'));
    $r = $rn->prepareCloseAllEarly($ed, $member, ['reason' => $reason], $running);
    $check('a member cannot close all runoffs', $has($r, 'permission'));
    $r = $rn->prepareCloseEarly($ed, $actor, ['reason' => 'short'] + $close, $running);
    $check('closing a runoff needs a reason of at least 10 characters', $has($r, 'reason'));
    $r = $rn->prepareCloseEarly($ed, $actor, ['reason' => str_repeat('x', 501)] + $close, $running);
    $check('and at most 500', $has($r, 'reason'));
    $r = $rn->prepareCloseAllEarly($ed, $actor, ['reason' => 'short'], $running);
    $check('the bulk action needs the same reason', $has($r, 'reason'));
    $r = $rn->prepareCloseEarly($ed, $actor, ['category' => 'no-such-category'] + $close, $running);
    $check('an unknown category is refused', $has($r, 'edition'));

    $prepared = $rn->prepareCloseEarly($ed, $actor, $close, $running);
    $check('a running runoff can be closed early', isset($prepared['context']));
    $rn->commitCloseEarly($prepared['context'], $actor, $running);
    $ra = $row($a);
    $check('the close time, the actor and the reason are stored, and the scheduled end is untouched',
        $ra['closed_early_at'] === '2094-02-07 10:00:00' && (int) $ra['closed_early_by'] === (int) $actor['id']
        && $ra['closed_early_reason'] === $reason && $ra['closes_at'] === '2094-02-10 00:00:00');
    $check('the other category stays open', $row($b)['closed_early_at'] === null);
    $r = $rn->submit($voters[2], [$a => $nomA[0]], $running);
    $check('votes after the early close are refused for that category', $r['success'] === false && $r['results'][$a]['status'] === 'closed');
    $r = $rn->submit($voters[2], [$b => $nomB[0]], $running);
    $check('and still accepted in the other', $r['success'] === true);
    $check('closing early changes no phase and calculates nothing',
        $one('SELECT phase FROM anaa_editions WHERE id = ?', [$ed]) === 'voting'
        && (int) $one('SELECT COUNT(*) FROM anaa_result_revisions WHERE edition_id = ?', [$ed]) === 1);
    $r = $rs->calculateAfterRunoffs($ed, $actor, $running);
    $check('results still cannot be calculated while the other runoff is open (409)', $r['success'] === false && $r['status'] === 409);
    $r = $rn->prepareCloseEarly($ed, $actor, $close, $running);
    $check('closing the same runoff again is refused', $has($r, 'edition') && str_contains($r['errors']['edition'], 'already closed'));

    try {
        $rn->commitCloseEarly($prepared['context'], $actor, $running);
        $threw = false;
    } catch (AwardsException $e) {
        $threw = true;
    }
    $check('a replayed commit is refused under the lock', $threw);

    $prepared = $rn->prepareCloseAllEarly($ed, $actor, ['reason' => $reason], $running);
    $check('the bulk action finds only the runoff that is still open', isset($prepared['context']));
    $out = $rn->commitCloseAllEarly($prepared['context'], $actor, $running);
    $check('it closes exactly that one, and reports it', $out['metadata']['categories'] === 1 && $out['metadata']['slugs'] === $b
        && $row($b)['closed_early_at'] === '2094-02-07 10:00:00' && $row($b)['closed_early_reason'] === $reason);
    $check('each category closed in bulk gets its own audit row', $audit('anaa.runoff.closed_early', $ed) === 1);
    $r = $rn->prepareCloseAllEarly($ed, $actor, ['reason' => $reason], $running);
    $check('with everything closed, the bulk action is refused', $has($r, 'edition'));
    $r = $rs->calculateAfterRunoffs($ed, $actor, $running);
    $check('once every runoff is closed early, the results can be calculated as revision 2', $r['success'] === true && $r['revision'] === 2);

    // ======================================================================================
    // Scenario 2: the bulk action closes every open runoff, audited per category
    // ======================================================================================
    $sql('UPDATE anaa_editions SET is_active = NULL WHERE id = ?', [$ed]);
    $s = $build(2095, 'zz-rc2');
    $ed = $s['edition_id'];
    [$a, $b] = [$s['a'], $s['b']];
    $running = $at('2095-02-07 10:00:00');
    $row = fn (string $slug): array => $pdo->query("SELECT * FROM anaa_runoffs WHERE category_id = " . (int) $s['categories'][$slug])->fetch();

    $prepared = $rn->prepareCloseAllEarly($ed, $actor, ['reason' => $reason], $running);
    $check('with two runoffs open, the bulk action is accepted', isset($prepared['context']));
    $out = $rn->commitCloseAllEarly($prepared['context'], $actor, $running);
    $check('it closes both and reports the count', $out['metadata']['categories'] === 2
        && $row($a)['closed_early_at'] !== null && $row($b)['closed_early_at'] !== null);
    $logged = implode(' ', $pdo->query("SELECT metadata FROM admin_audit_logs WHERE action = 'anaa.runoff.closed_early' AND resource_id = '{$ed}'")->fetchAll(PDO::FETCH_COLUMN));
    $check('each category has its own audit row, with its slug and the reason',
        $audit('anaa.runoff.closed_early', $ed) === 2 && str_contains($logged, $a) && str_contains($logged, $b) && str_contains($logged, 'after a problem'));
    $check('the phase is unchanged and no revision was created',
        $one('SELECT phase FROM anaa_editions WHERE id = ?', [$ed]) === 'voting'
        && (int) $one('SELECT COUNT(*) FROM anaa_result_revisions WHERE edition_id = ?', [$ed]) === 1);
    $r = $rn->prepareCloseEarly($ed, $actor, ['category' => $a, 'reason' => $reason], $running);
    $check('a single close afterwards is refused', $has($r, 'edition'));
    $r = $rs->calculateAfterRunoffs($ed, $actor, $running);
    $check('and the results can then be calculated', $r['success'] === true && $r['revision'] === 2);
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

$left = (int) $pdo->query('SELECT COUNT(*) FROM anaa_editions WHERE award_year IN (2094, 2095)')->fetchColumn()
    + (int) $pdo->query("SELECT COUNT(*) FROM users WHERE email LIKE '%@anaa-rc.invalid'")->fetchColumn();
$check('everything was rolled back', $left === 0);

echo PHP_EOL . "Passed: {$pass}, Failed: {$fail}" . PHP_EOL;
exit($fail === 0 ? 0 : 1);