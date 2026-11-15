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
use App\Services\Awards\AwardsException;
use App\Services\Awards\CatalogueService;
use App\Services\Awards\CategoryService;
use App\Services\Awards\DailyWindow;
use App\Services\Awards\EditionService;
use App\Services\Awards\NominationReviewService;
use App\Services\Awards\PhaseService;
use App\Services\Awards\PhaseStatus;
use App\Services\Awards\Ranking;
use App\Services\Awards\ShortlistService;

$pass = 0;
$fail = 0;

$check = function (string $name, bool $ok) use (&$pass, &$fail): void {
    $ok ? $pass++ : $fail++;
    fwrite($ok ? STDOUT : STDERR, ($ok ? '  PASS  ' : '  FAIL  ') . $name . PHP_EOL);
};

// ================= Pure ranking =================
$r = Ranking::rank([1 => 10, 2 => 9, 3 => 8, 4 => 7, 5 => 6, 6 => 6, 7 => 3], 5);
$check('a tie at the cutoff: both advance and share the rank',
    $r[5]['rank'] === 5 && $r[6]['rank'] === 5 && $r[5]['qualifies'] && $r[6]['qualifies']
    && !$r[7]['qualifies'] && $r[7]['rank'] === 7);
$check('a cutoff tie is flagged, a clear qualifier is not', $r[5]['cutoff_tie'] && $r[6]['cutoff_tie'] && !$r[4]['cutoff_tie']);
$r = Ranking::rank([1 => 10, 2 => 9, 3 => 8, 4 => 7, 5 => 7, 6 => 7, 7 => 3], 5);
$check('a tie that straddles the limit line advances everyone, exceeding the limit',
    $r[4]['rank'] === 4 && $r[5]['rank'] === 4 && $r[6]['rank'] === 4
    && $r[4]['qualifies'] && $r[5]['qualifies'] && $r[6]['qualifies'] && !$r[7]['qualifies']
    && $r[4]['cutoff_tie'] && $r[6]['cutoff_tie']);
$r = Ranking::rank([1 => 4, 2 => 4, 3 => 2], 2);
$check('a tie that exactly fills the limit is not a cutoff tie',
    $r[1]['qualifies'] && $r[2]['qualifies'] && !$r[1]['cutoff_tie'] && !$r[3]['qualifies'] && $r[3]['rank'] === 3);
$r = Ranking::rank([1 => 0, 2 => 0], 2);
$check('a candidate with no nominations never advances', !$r[1]['qualifies'] && !$r[2]['qualifies']);
$r = Ranking::rank([1 => 3, 2 => 0, 3 => 0], 5);
$check('only nominated candidates advance even when the limit is larger',
    $r[1]['qualifies'] && !$r[2]['qualifies'] && !$r[3]['qualifies']);

// ================= Database scenario (rolled back) =================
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
$audit = fn (string $action, int $id): int => (int) $one('SELECT COUNT(*) FROM admin_audit_logs WHERE action = ? AND resource_id = ?', [$action, (string) $id]);
$at = static fn (string $time): DateTimeImmutable => DailyWindow::parse($time);
$mkUser = function (string $name) use ($pdo, $sql): array {
    $sql('INSERT INTO users (fullname, email, email_verified_at) VALUES (?, ?, ?)',
        [$name, strtolower($name) . '-' . bin2hex(random_bytes(3)) . '@anaa-test.invalid', '2026-01-01 00:00:00']);
    $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ?');
    $stmt->execute([(int) $pdo->lastInsertId()]);
    return $stmt->fetch();
};

$pdo->beginTransaction();

try {
    $sql('UPDATE anaa_editions SET is_active = NULL WHERE is_active = 1');
    $e = EditionService::make();
    $c = CategoryService::make();
    $k = CatalogueService::make();
    $s = ShortlistService::make();
    $p = PhaseService::make();
    $rv = NominationReviewService::make();

    $users = [];

    for ($i = 0; $i < 5; $i++) {
        $users[] = $mkUser("Rev{$i}");
    }

    $plain = ['id' => (int) $users[0]['id'], 'role' => 'member'];
    $edId = (int) $e->create(['award_year' => 2098, 'eligibility_start' => '2025-01-01', 'eligibility_end' => '2025-12-31'], $actor)['edition']['id'];

    $a = [];

    foreach (range(1, 12) as $i) {
        $a[$i] = (int) ($k->create(['entry_type' => 'anime', 'title' => 'ZZ Rev Anime ' . chr(64 + $i), 'release_date' => '2025-05-05'], [], $actor)['entry']['id'] ?? 0);
    }

    $k->setEligibilityBulk($edId, array_values($a), true, $actor);
    $mkCat = static fn (string $slug, int $short, int $official): array => ['name' => strtoupper($slug), 'slug' => $slug,
        'entry_type' => 'anime', 'shortlist_limit' => $short, 'official_limit' => $official];
    $catA = (int) $c->create($edId, $mkCat('zz-rev-a', 6, 3), [], $actor)['category']['id'];
    $catB = (int) $c->create($edId, $mkCat('zz-rev-b', 3, 2), [], $actor)['category']['id'];
    $catC = (int) $c->create($edId, $mkCat('zz-rev-c', 3, 2), [], $actor)['category']['id'];
    $s->add($catA, [$a[1], $a[2], $a[3], $a[4], $a[5], $a[6]], $actor);
    $s->add($catB, [$a[7], $a[8], $a[9]], $actor);
    $s->add($catC, [$a[10], $a[11], $a[12]], $actor);
    $s->publish($edId, $actor);

    $sql("INSERT INTO anaa_phase_windows (edition_id, phase, first_day, last_day, opens_at, closes_at)
        VALUES (?, 'nominations', '2098-01-10', '2098-01-12', '2098-01-10 06:00:00', '2098-01-13 00:00:00')", [$edId]);
    $r = $p->startNominations($edId, $actor);
    $check('the fixture edition starts nominations', $r['success'] === true);

    $pn = fn (int $cat, int $entry): int => (int) $one('SELECT id FROM anaa_potential_nominees WHERE category_id = ? AND entry_id = ?', [$cat, $entry]);
    $slot = [];
    $addNoms = function (int $cat, int $pnId, int $times, ?int $onlyUser = null) use (&$slot, $sql, $users, $edId): void {
        for ($i = 0; $i < $times; $i++) {
            if ($onlyUser !== null) {
                $key = "u{$cat}-{$onlyUser}";
                $n = $slot[$key] ?? 0;
                $slot[$key] = $n + 1;
                $userId = (int) $users[$onlyUser]['id'];
                $day = (new DateTimeImmutable('2098-02-10'))->modify("+{$n} days")->format('Y-m-d');
            } else {
                $n = $slot[$cat] ?? 0;
                $slot[$cat] = $n + 1;
                $userId = (int) $users[$n % 5]['id'];
                $day = (new DateTimeImmutable('2098-01-10'))->modify('+' . intdiv($n, 5) . ' days')->format('Y-m-d');
            }

            $sql('INSERT INTO anaa_nominations (edition_id, category_id, potential_nominee_id, user_id, nomination_day)
                VALUES (?, ?, ?, ?, ?)', [$edId, $cat, $pnId, $userId, $day]);
        }
    };

    // Category A: 5, 4, 3, 3, 3, 1 with an official limit of 3 (a cutoff tie across the three 3s).
    foreach ([1 => 5, 2 => 4, 3 => 3, 4 => 3, 5 => 3, 6 => 1] as $i => $times) {
        $addNoms($catA, $pn($catA, $a[$i]), $times);
    }

    // Category B: 2, 2, 1 with a limit of 2 (a tie that exactly fills the limit).
    foreach ([7 => 2, 8 => 2, 9 => 1] as $i => $times) {
        $addNoms($catB, $pn($catB, $a[$i]), $times);
    }

    // Category C: one candidate with 3 submissions from a single member, the others none.
    $addNoms($catC, $pn($catC, $a[10]), 3, 0);

    $early = $at('2098-01-11 10:00:00');
    $r = $rv->review($edId, $early);
    $check('before the close the review shows live counts and cannot generate',
        $r['success'] === true && $r['state'] === 'live' && $r['can_generate'] === false && $r['can_confirm'] === false
        && count($r['categories']) === 3);
    $liveA = $r['categories'][0];
    $check('live counts and shares are computed',
        $liveA['total_submissions'] === 19 && $liveA['candidates'][0]['nominations'] === 5
        && $liveA['candidates'][0]['share'] === 26.3);

    $r = $rv->generateSnapshot($edId, $actor, $early);
    $check('rankings cannot be generated while nominations are open (409)', $r['success'] === false && $r['status'] === 409);
    $reason = 'The shortlist is settled and the community has stopped nominating.';
    $r = $rv->prepareCloseEarly($edId, $plain, ['reason' => $reason], $early);
    $check('a member cannot close nominations', isset($r['errors']['permission']));
    $r = $rv->prepareCloseEarly($edId, $actor, ['reason' => 'too short'], $early);
    $check('closing early needs a reason of at least 10 characters', isset($r['errors']['reason']));
    $r = $rv->prepareCloseEarly($edId, $actor, ['reason' => str_repeat('x', 501)], $early);
    $check('and at most 500', isset($r['errors']['reason']));
    $r = $rv->prepareCloseEarly($edId, $actor, ['reason' => $reason], $at('2098-01-09 10:00:00'));
    $check('nominations that have not opened cannot be closed early', isset($r['errors']['edition']));
    $prepared = $rv->prepareCloseEarly($edId, $actor, ['reason' => $reason], $early);
    $check('a running period can be closed early with a reason', isset($prepared['context']));
    $rv->commitCloseEarly($prepared['context'], $actor, $early);
    $windowRow = $pdo->query("SELECT closed_early_at, closed_early_reason FROM anaa_phase_windows WHERE edition_id = {$edId} AND phase = 'nominations'")->fetch();
    $check('the close time and reason are stored',
        $windowRow['closed_early_at'] === '2098-01-11 10:00:00' && $windowRow['closed_early_reason'] === $reason);
    $check('closing early does not start voting: the phase stays Nominations and no transition is recorded',
        $e->get($edId)['phase'] === 'nominations'
        && (int) $one('SELECT COUNT(*) FROM anaa_phase_transitions WHERE edition_id = ?', [$edId]) === 1);
    $r = $rv->prepareCloseEarly($edId, $actor, ['reason' => $reason], $at('2098-01-11 11:00:00'));
    $check('closing twice is refused', isset($r['errors']['edition']));

    try {
        $rv->commitCloseEarly($prepared['context'], $actor, $at('2098-01-11 11:00:00'));
        $again = false;
    } catch (AwardsException $x) {
        $again = $x->statusCode() === 409;
    }

    $check('and refused again under the lock (409)', $again);
    $after = $at('2098-01-11 12:00:00');
    $r = $rv->generateSnapshot($edId, $plain, $after);
    $check('a member cannot generate rankings (403)', $r['success'] === false && $r['status'] === 403);
    $r = $rv->generateSnapshot($edId, $actor, $after);
    $check('rankings are generated for every candidate', $r['success'] === true && $r['categories'] === 3 && $r['candidates'] === 12);

    $snap = function (int $cat, int $entryIndex) use ($pdo, $a): array {
        $stmt = $pdo->prepare('SELECT s.* FROM anaa_nomination_snapshots s
            INNER JOIN anaa_potential_nominees pn ON pn.id = s.potential_nominee_id WHERE s.category_id = ? AND pn.entry_id = ?');
        $stmt->execute([$cat, $a[$entryIndex]]);
        return $stmt->fetch();
    };
    $sa = [1 => $snap($catA, 1), 3 => $snap($catA, 3), 6 => $snap($catA, 6)];
    $check('category A: the leader is rank 1 with 5 submissions from 5 members',
        (int) $sa[1]['rank_position'] === 1 && (int) $sa[1]['nomination_count'] === 5 && (int) $sa[1]['distinct_members'] === 5);
    $check('category A: the three-way tie shares rank 3, qualifies and is flagged',
        (int) $sa[3]['rank_position'] === 3 && (int) $sa[3]['qualifies'] === 1 && (int) $sa[3]['is_cutoff_tie'] === 1);
    $check('category A: the last candidate does not qualify', (int) $sa[6]['rank_position'] === 6 && (int) $sa[6]['qualifies'] === 0);
    $qualifiedA = (int) $one('SELECT COUNT(*) FROM anaa_nomination_snapshots WHERE category_id = ? AND qualifies = 1', [$catA]);
    $check('category A: five candidates advance although the limit is three', $qualifiedA === 5);
    $check('category B: the two leaders advance without a cutoff flag',
        (int) $one('SELECT COUNT(*) FROM anaa_nomination_snapshots WHERE category_id = ? AND qualifies = 1', [$catB]) === 2
        && (int) $one('SELECT COUNT(*) FROM anaa_nomination_snapshots WHERE category_id = ? AND is_cutoff_tie = 1', [$catB]) === 0);
    $sc = $snap($catC, 10);
    $check('category C: submissions and distinct members are kept apart',
        (int) $sc['nomination_count'] === 3 && (int) $sc['distinct_members'] === 1);
    $check('the limit that applied is stored', (int) $sa[1]['official_limit'] === 3);

    $r = $rv->generateSnapshot($edId, $actor, $after);
    $check('generating again is harmless',
        $r['success'] === true && ($r['already_generated'] ?? false) === true
        && (int) $one('SELECT COUNT(*) FROM anaa_nomination_snapshots WHERE edition_id = ?', [$edId]) === 12
        && $audit('anaa.rankings.generated', $edId) === 1);

    $addNoms($catB, $pn($catB, $a[9]), 1); // arrives after the snapshot (SQL stands in for any late write)
    $r = $rv->review($edId, $after);
    $reviewB = $r['categories'][1];
    $check('the final review reads the frozen ranking, not the live table',
        $r['state'] === 'final' && $r['can_confirm'] === true && $r['can_generate'] === false
        && $reviewB['total_submissions'] === 5 && $reviewB['candidates'][2]['nominations'] === 1);
    $reviewA = $r['categories'][0];
    $reviewC = $r['categories'][2];
    $check('the review flags cutoff ties and categories that need an exception',
        $reviewA['cutoff_tie'] === true && $reviewA['qualified'] === 5 && $reviewC['needs_exception'] === true
        && $reviewC['candidates'][0]['repeat_ratio'] === 3.0 && $reviewB['cutoff_tie'] === false);

    // ================= Confirmation =================
    $r = $rv->prepareConfirm($edId, $actor, [], $after);
    $check('confirmation is refused for a category with too few nominated candidates',
        isset($r['errors']['zz-rev-c']) && !isset($r['errors']['zz-rev-a']) && !isset($r['errors']['zz-rev-b']));
    $c2 = $pn($catC, $a[11]);
    $c1 = $pn($catC, $a[10]);
    $cases = [
        'two exceptions where one is needed' => ['zz-rev-c' => ['candidates' => [$c2, $pn($catC, $a[12])], 'reason' => 'Only one candidate was nominated at all.']],
        'a reason that is too short' => ['zz-rev-c' => ['candidates' => [$c2], 'reason' => 'short']],
        'a candidate that already qualified' => ['zz-rev-c' => ['candidates' => [$c1], 'reason' => 'Only one candidate was nominated at all.']],
        'a candidate from another category' => ['zz-rev-c' => ['candidates' => [$pn($catB, $a[9])], 'reason' => 'Only one candidate was nominated at all.']],
        'an exception where none is needed' => ['zz-rev-c' => ['candidates' => [$c2], 'reason' => 'Only one candidate was nominated at all.'],
            'zz-rev-a' => ['candidates' => [$pn($catA, $a[6])], 'reason' => 'I would like this one too.']],
        'an unknown category' => ['zz-rev-c' => ['candidates' => [$c2], 'reason' => 'Only one candidate was nominated at all.'], 'zz-nope' => ['candidates' => [1], 'reason' => 'Whatever it is.']],
    ];

    foreach ($cases as $name => $exceptions) {
        $r = $rv->prepareConfirm($edId, $actor, ['exceptions' => $exceptions], $after);
        $check("rejected: {$name}", isset($r['errors']));
    }

    $prepared = $rv->prepareConfirm($edId, $actor, ['exceptions' => ['zz-rev-c' => [
        'candidates' => [$c2], 'reason' => 'Only one candidate was nominated, so the next shortlisted entry makes it a real contest.']]], $after);
    $check('a valid narrow exception is accepted', isset($prepared['context']) && $prepared['context']['exceptions'] === 1);

    $r = $rv->startVoting($edId, $actor, $after);
    $failing = $r['success'] === false && isset($r['checklist'])
        ? array_column(array_filter($r['checklist'], fn ($i) => !$i['passed']), 'key') : [];
    $check('voting cannot start before the nominees are confirmed',
        in_array('nominees', $failing, true) && in_array('voting_window', $failing, true) && in_array('runoff', $failing, true)
        && !in_array('rankings', $failing, true) && !in_array('closed', $failing, true));

    $result = $rv->commitConfirm($prepared['context'], $actor, $after);
    $check('confirmation writes the official nominees',
        (int) $one('SELECT COUNT(*) FROM anaa_official_nominees WHERE edition_id = ?', [$edId]) === 9
        && $result['metadata']['nominees'] === 9 && $result['metadata']['exceptions'] === 1);
    $ballotA = $pdo->prepare('SELECT title, position FROM anaa_official_nominees WHERE category_id = ? ORDER BY position');
    $ballotA->execute([$catA]);
    $titles = array_column($ballotA->fetchAll(), 'title');
    $check('the ballot is alphabetical, not in ranking order',
        $titles === ['ZZ Rev Anime A', 'ZZ Rev Anime B', 'ZZ Rev Anime C', 'ZZ Rev Anime D', 'ZZ Rev Anime E']);
    $exceptionRow = $pdo->prepare("SELECT selection_source, exception_reason, nomination_count FROM anaa_official_nominees WHERE category_id = ? AND selection_source = 'exception'");
    $exceptionRow->execute([$catC]);
    $row = $exceptionRow->fetch();
    $check('the exception is recorded with its reason and its true count',
        $row !== false && str_contains((string) $row['exception_reason'], 'real contest') && (int) $row['nomination_count'] === 0);
    $window = $pdo->query("SELECT * FROM anaa_phase_windows WHERE edition_id = {$edId} AND phase = 'nominations'")->fetch();
    $check('the nominations review is stamped, so the status is ready_for_transition',
        $window['review_confirmed_at'] !== null && PhaseStatus::derive('nominations', $window, $after)['status'] === 'ready_for_transition');

    $r = $rv->prepareConfirm($edId, $actor, [], $after);
    $check('confirming twice is refused in prepare', isset($r['errors']['edition']));

    try {
        $rv->commitConfirm($prepared['context'], $actor, $after);
        $second = false;
    } catch (AwardsException $x) {
        $second = $x->statusCode() === 409;
    }

    $check('and again under the lock, without creating more rows',
        $second && (int) $one('SELECT COUNT(*) FROM anaa_official_nominees WHERE edition_id = ?', [$edId]) === 9);

    // ================= Starting voting =================
    $r = $rv->startVoting($edId, $actor, $after);
    $failing = $r['success'] === false ? array_column(array_filter($r['checklist'], fn ($i) => !$i['passed']), 'key') : [];
    $check('confirmed nominees alone are not enough: the voting period and runoff rules are still missing',
        $failing === ['voting_window', 'runoff']);
    $r = $e->saveRunoff($edId, ['voter_scope' => 'all_members', 'duration_days' => 3, 'fallback_method' => 'admin_selection'], $actor);
    $check('the runoff rules are saved', $r['success'] === true);
    $r = $p->saveWindow($edId, 'voting', ['first_day' => '2098-02-01', 'last_day' => '2098-02-05'], $actor);
    $check('a voting period is saved while nominations are in review', $r['success'] === true);
    $r = $rv->votingChecklist($edId, $after);
    $check('the voting checklist is ready', $r['success'] === true && $r['ready'] === true);
    $r = $rv->startVoting($edId, $plain, $after);
    $check('a member cannot start voting (403)', $r['success'] === false && $r['status'] === 403);
    $r = $rv->startVoting($edId, $actor, $after);
    $check('a ready edition moves to Voting', $r['success'] === true && $e->get($edId)['phase'] === 'voting');
    $check('the transition is recorded and audited',
        (int) $one('SELECT COUNT(*) FROM anaa_phase_transitions WHERE edition_id = ?', [$edId]) === 2
        && $audit('anaa.phase.transitioned', $edId) === 2);
    $r = $rv->startVoting($edId, $actor, $after);
    $check('starting voting twice is refused (409)', $r['success'] === false && $r['status'] === 409);
    $r = $rv->generateSnapshot($edId, $actor, $after);
    $check('rankings cannot be generated once voting has started (409)', $r['success'] === false && $r['status'] === 409);

    // ================= Database guarantees =================
    $entryOfA = $a[1];

    try {
        $pdo->exec("INSERT INTO anaa_official_nominees (edition_id, category_id, entry_id, snapshot_id, position, title,
            nomination_count, distinct_members, rank_position) VALUES ({$edId}, {$catA}, {$entryOfA}, {$sa[1]['id']}, 9, 'Dup', 1, 1, 1)");
        $dup = false;
    } catch (PDOException) {
        $dup = true;
    }

    $check('the database refuses a candidate appearing twice on a ballot', $dup);

    try {
        $pdo->exec("DELETE FROM anaa_nomination_snapshots WHERE id = {$sa[1]['id']}");
        $deleted = true;
    } catch (PDOException) {
        $deleted = false;
    }

    $check('a snapshot row that a ballot depends on cannot be deleted', $deleted === false);
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

$left = (int) $pdo->query('SELECT COUNT(*) FROM anaa_editions WHERE award_year = 2098')->fetchColumn()
    + (int) $pdo->query("SELECT COUNT(*) FROM users WHERE email LIKE '%@anaa-test.invalid'")->fetchColumn();
$check('everything was rolled back', $left === 0);

echo PHP_EOL . "Passed: {$pass}, Failed: {$fail}" . PHP_EOL;
exit($fail === 0 ? 0 : 1);