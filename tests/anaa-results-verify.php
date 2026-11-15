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
use App\Models\AnaaVoteInvalidation;
use App\Services\Awards\DailyWindow;
use App\Services\Awards\Outcome;
use App\Services\Awards\ResultsService;
use App\Services\Awards\VoteIntegrityService;
use App\Services\Awards\VotingService;

$pass = 0;
$fail = 0;

$check = function (string $name, bool $ok) use (&$pass, &$fail): void {
    $ok ? $pass++ : $fail++;
    fwrite($ok ? STDOUT : STDERR, ($ok ? '  PASS  ' : '  FAIL  ') . $name . PHP_EOL);
};

// ================= Pure outcome rules =================
$check('leaders(): the single highest, or every nominee when nobody has votes',
    Outcome::leaders([5 => 3, 6 => 1]) === [5] && Outcome::leaders([5 => 0, 6 => 0]) === [5, 6] && Outcome::leaders([]) === []);
$check('one original leader is a winner', Outcome::decide([5], null) === ['outcome' => 'winner', 'leader' => 5]);
$check('a tie, including zero votes, is a tie with no leader', Outcome::decide([5, 6], null) === ['outcome' => 'tie', 'leader' => null]);
$check('an open runoff is pending', Outcome::decide([5, 6], ['closed' => false, 'leaders' => [], 'voided' => false])['outcome'] === 'runoff_pending');
$check('a closed runoff with one leader has a runoff winner',
    Outcome::decide([5, 6], ['closed' => true, 'leaders' => [6], 'voided' => false]) === ['outcome' => 'runoff_winner', 'leader' => 6]);
$check('a closed runoff that is still tied is a runoff tie (admin_selection next, never a second runoff)',
    Outcome::decide([5, 6], ['closed' => true, 'leaders' => [5, 6], 'voided' => false]) === ['outcome' => 'runoff_tie', 'leader' => null]);
$check('a kept runoff decides the category even if the original vote now has one leader',
    Outcome::decide([5], ['closed' => true, 'leaders' => [6], 'voided' => false]) === ['outcome' => 'runoff_winner', 'leader' => 6]);
$check('a voided runoff falls back to the original vote',
    Outcome::decide([5], ['closed' => true, 'leaders' => [6], 'voided' => true]) === ['outcome' => 'winner', 'leader' => 5]);

// ================= Database scenario =================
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

$pdo->beginTransaction();

try {
    $sql('UPDATE anaa_editions SET is_active = NULL WHERE is_active = 1');
    $fx = anaaVotingFixture($pdo, $actor, 2095, 5, 'anaa-res.invalid', 'zz-res');
    $edId = $fx['edition_id'];
    [$slugA, $slugB] = array_keys($fx['categories']);
    $catA = $fx['categories'][$slugA];
    $catB = $fx['categories'][$slugB];
    $nomA = $fx['nominees'][$slugA];
    $nomB = $fx['nominees'][$slugB];
    $voters = $fx['voters'];
    $uid = static fn (int $i): int => (int) $voters[$i]['id'];
    $v = VotingService::make();
    $rs = ResultsService::make();
    $vi = VoteIntegrityService::make();
    $ledger = new AnaaVoteInvalidation($pdo);
    $d1 = '2095-02-01 10:00:00';
    $d2 = '2095-02-02 10:00:00';
    $closed = $at('2095-02-06 12:00:00');

    // Category A: nomA[0] gets 3 (voter 0 twice, voter 1), nomA[1] gets 1. Category B: 2 against 2.
    $v->submit($voters[0], [$slugA => $nomA[0], $slugB => $nomB[0]], $at($d1));
    $v->submit($voters[1], [$slugA => $nomA[0], $slugB => $nomB[1]], $at($d1));
    $v->submit($voters[2], [$slugA => $nomA[1], $slugB => $nomB[0]], $at($d1));
    $v->submit($voters[3], [$slugB => $nomB[1]], $at($d1));
    $v->submit($voters[0], [$slugA => $nomA[0]], $at($d2));

    $rev = fn (int $n): int => (int) $one('SELECT id FROM anaa_result_revisions WHERE edition_id = ? AND revision = ?', [$edId, $n]);
    $revCount = fn (): int => (int) $one('SELECT COUNT(*) FROM anaa_result_revisions WHERE edition_id = ?', [$edId]);
    $resultRows = fn (int $revId): array => $pdo->query("SELECT category_id, stage, official_nominee_id, votes, distinct_voters, rank_position, percent, margin
        FROM anaa_results WHERE revision_id = {$revId} ORDER BY category_id, stage, official_nominee_id")->fetchAll();
    $nominee = function (int $revId, int $nomineeId) use ($pdo): array {
        $stmt = $pdo->prepare("SELECT * FROM anaa_results WHERE revision_id = ? AND stage = 'original' AND official_nominee_id = ?");
        $stmt->execute([$revId, $nomineeId]);
        return $stmt->fetch();
    };
    $category = function (int $revId, int $categoryId) use ($pdo): array {
        $stmt = $pdo->prepare('SELECT * FROM anaa_result_categories WHERE revision_id = ? AND category_id = ?');
        $stmt->execute([$revId, $categoryId]);
        return $stmt->fetch();
    };

    // ---- Calculating -----------------------------------------------------------------------------
    $r = $rs->calculate($edId, $actor, $at('2095-02-03 10:00:00'));
    $check('results cannot be calculated while voting is open (409)', $r['success'] === false && $r['status'] === 409);
    $r = $rs->calculate($edId, ['id' => $uid(0), 'role' => 'member'], $closed);
    $check('a member cannot calculate results (403)', $r['success'] === false && $r['status'] === 403);
    $r = $rs->calculate($edId, $actor, $closed);
    $check('after voting closes the first revision is calculated', $r['success'] === true && $r['revision'] === 1 && $r['ties'] === 1);

    $rev1 = $rev(1);
    $a0 = $nominee($rev1, $nomA[0]);
    $a1 = $nominee($rev1, $nomA[1]);
    $check('the leader: 3 votes from 2 members, rank 1, 75.00 percent, lead of 2',
        (int) $a0['votes'] === 3 && (int) $a0['distinct_voters'] === 2 && (int) $a0['rank_position'] === 1
        && (string) $a0['percent'] === '75.00' && (int) $a0['margin'] === 2);
    $check('the other nominee: 1 vote, rank 2, 25.00 percent, no margin',
        (int) $a1['votes'] === 1 && (int) $a1['rank_position'] === 2 && (string) $a1['percent'] === '25.00' && $a1['margin'] === null);
    $cA = $category($rev1, $catA);
    $check('category A is a winner with 4 votes from 3 members, not flagged',
        $cA['outcome'] === 'winner' && (int) $cA['leader_nominee_id'] === $nomA[0] && (int) $cA['total_votes'] === 4
        && (int) $cA['distinct_voters'] === 3 && (int) $cA['needs_review'] === 0);
    $b0 = $nominee($rev1, $nomB[0]);
    $cB = $category($rev1, $catB);
    $check('category B is a tie: both rank 1, 50.00 percent, margin 0, no leader',
        (int) $b0['rank_position'] === 1 && (string) $b0['percent'] === '50.00' && (int) $b0['margin'] === 0
        && $cB['outcome'] === 'tie' && $cB['leader_nominee_id'] === null && (int) $cB['distinct_voters'] === 4);
    $r = $rs->calculate($edId, $actor, $closed);
    $check('calculating again is harmless', ($r['already_calculated'] ?? false) === true && $revCount() === 1
        && $audit('anaa.results.calculated', $edId) === 1);

    $view = $rs->view($edId);
    $check('view() reports the current revision for administrators',
        $view['success'] === true && $view['current']['revision'] === 1 && $view['current']['confirmed'] === false
        && count($view['current']['categories']) === 2 && $view['current']['categories'][0]['nominees'][0]['votes'] === 3);

    // ---- Ban invalidation ------------------------------------------------------------------------
    $before = $resultRows($rev1);
    $sql('UPDATE users SET banned_at = ? WHERE id = ?', ['2095-01-01 00:00:00', $uid(2)]);
    $r = $vi->invalidateForBannedMember($uid(2), null, $closed);
    $check('banning a voter removes their votes and creates revision 2',
        $r['success'] === true && $r['status'] === 'invalidated' && $r['votes'] === 2 && $r['revision'] === 2
        && (int) $one('SELECT COUNT(*) FROM anaa_votes WHERE user_id = ?', [$uid(2)]) === 0);
    $check('revision 1 is unchanged: the historical numbers are exactly what they were', $resultRows($rev1) === $before);
    $rev2 = $rev(2);
    $check('revision 2 is unconfirmed', $one('SELECT confirmed_at FROM anaa_result_revisions WHERE id = ?', [$rev2]) === null);
    $check('revision 2 links the invalidation that caused it',
        (int) $one('SELECT invalidation_id FROM anaa_result_revisions WHERE id = ?', [$rev2]) > 0);
    $cA2 = $category($rev2, $catA);
    $cB2 = $category($rev2, $catB);
    $check('category A still has the same winner, so it is not flagged', $cA2['outcome'] === 'winner' && (int) $cA2['needs_review'] === 0
        && (string) $nominee($rev2, $nomA[0])['percent'] === '100.00');
    $check('category B went from a tie to a winner, so it is flagged for review',
        $cB2['outcome'] === 'winner' && (int) $cB2['leader_nominee_id'] === $nomB[1] && (int) $cB2['needs_review'] === 1
        && str_contains((string) $cB2['review_note'], 'revision 1'));
    $check('the ban is audited once and the ledger holds one row',
        $audit('anaa.votes.invalidated', $edId) === 1
        && (int) $one('SELECT COUNT(*) FROM anaa_vote_invalidations WHERE edition_id = ? AND user_id = ?', [$edId, $uid(2)]) === 1);

    $r = $vi->invalidateForBannedMember($uid(2), null, $closed);
    $check('processing the same ban again changes nothing and audits nothing',
        $r['success'] === true && $r['status'] === 'ignored' && $revCount() === 2 && $audit('anaa.votes.invalidated', $edId) === 1);
    $check('the ledger refuses a second claim for the same ban', $ledger->claim($edId, $uid(2), '2095-01-01 00:00:00') === null);

    $sql('UPDATE users SET banned_at = ? WHERE id = ?', ['2095-01-02 00:00:00', $uid(3)]);
    $r = $vi->invalidateForBannedMember($uid(3), null, $closed);
    $rev3 = $rev(3);
    $check('a second ban makes revision 3; category B is a tie again and flagged',
        $r['status'] === 'invalidated' && $r['revision'] === 3 && $category($rev3, $catB)['outcome'] === 'tie'
        && (int) $category($rev3, $catB)['needs_review'] === 1 && (int) $category($rev3, $catA)['needs_review'] === 0);

    $sql('UPDATE users SET banned_at = ? WHERE id = ?', ['2095-01-03 00:00:00', $uid(4)]);
    $r = $vi->invalidateForBannedMember($uid(4), null, $closed);
    $check('a banned member with no votes is ignored, with no ledger row and no revision',
        $r['status'] === 'ignored' && $r['reason'] === 'no_votes' && $revCount() === 3
        && (int) $one('SELECT COUNT(*) FROM anaa_vote_invalidations WHERE user_id = ?', [$uid(4)]) === 0);
    $r = $vi->invalidateForBannedMember($uid(1), null, $closed);
    $check('a member who is not banned is ignored and keeps their votes',
        $r['status'] === 'ignored' && $r['reason'] === 'not_banned' && (int) $one('SELECT COUNT(*) FROM anaa_votes WHERE user_id = ?', [$uid(1)]) === 2);

    // ---- A runoff is never silently dropped --------------------------------------------------------
    $runoff = 'INSERT INTO anaa_runoffs (edition_id, category_id, first_day, last_day, opens_at, closes_at, voter_scope, trigger_revision_id, start_reason)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)';
    $sql($runoff, [$edId, $catB, '2095-02-07', '2095-02-09', '2095-02-07 06:00:00', '2095-02-10 00:00:00', 'all_members', $rev3, 'Tie for first place.']);
    $runoffId = (int) $pdo->lastInsertId();
    $sql('INSERT INTO anaa_runoff_nominees (runoff_id, category_id, official_nominee_id, original_votes) VALUES (?, ?, ?, 1), (?, ?, ?, 1)',
        [$runoffId, $catB, $nomB[0], $runoffId, $catB, $nomB[1]]);
    $sql('INSERT INTO anaa_runoff_votes (edition_id, runoff_id, official_nominee_id, user_id, vote_day) VALUES (?, ?, ?, ?, ?), (?, ?, ?, ?, ?)',
        [$edId, $runoffId, $nomB[0], $uid(0), '2095-02-07', $edId, $runoffId, $nomB[1], $uid(1), '2095-02-07']);

    $sql('UPDATE users SET banned_at = ? WHERE id = ?', ['2095-01-04 00:00:00', $uid(0)]);
    $r = $vi->invalidateForBannedMember($uid(0), null, $at('2095-02-12 12:00:00'));
    $rev4 = $rev(4);
    $runoffRow = $pdo->query("SELECT needs_review, review_decision, review_note FROM anaa_runoffs WHERE id = {$runoffId}")->fetch();
    $check('banning a member removes their original and runoff votes', $r['status'] === 'invalidated' && $r['votes'] === 3 && $r['runoff_votes'] === 1);
    $check('the runoff still exists, is flagged for review, and has no decision yet',
        $runoffRow !== false && (int) $runoffRow['needs_review'] === 1 && $runoffRow['review_decision'] === null);
    $check('the runoff ballot and the other member\'s runoff vote are untouched',
        (int) $one('SELECT COUNT(*) FROM anaa_runoff_nominees WHERE runoff_id = ?', [$runoffId]) === 2
        && (int) $one('SELECT COUNT(*) FROM anaa_runoff_votes WHERE runoff_id = ?', [$runoffId]) === 1);
    $cB4 = $category($rev4, $catB);
    $check('revision 4 decides the category from the runoff and flags it for review',
        $cB4['outcome'] === 'runoff_winner' && (int) $cB4['leader_nominee_id'] === $nomB[1] && (int) $cB4['needs_review'] === 1
        && $cB4['review_note'] === 'The runoff needs review.');
    $check('and keeps the original and runoff stages apart',
        (int) $one("SELECT COUNT(*) FROM anaa_results WHERE revision_id = ? AND category_id = ? AND stage = 'original'", [$rev4, $catB]) === 2
        && (int) $one("SELECT COUNT(*) FROM anaa_results WHERE revision_id = ? AND category_id = ? AND stage = 'runoff'", [$rev4, $catB]) === 2);
    $check('category A is not flagged', (int) $category($rev4, $catA)['needs_review'] === 0);

    // ---- The sweep ---------------------------------------------------------------------------------------
    // Member 1 is banned but still has votes, so the sweep has something to find.
    $sql('UPDATE users SET banned_at = ? WHERE id = ?', ['2095-01-05 00:00:00', $uid(1)]);
    $swept = $vi->sweep($at('2095-02-12 12:00:00'));
    $check('the sweep finds a banned member who still has votes and processes them once',
        $swept['processed'] === 1 && $swept['failed'] === 0
        && (int) $one('SELECT COUNT(*) FROM anaa_votes WHERE user_id = ?', [$uid(1)]) === 0
        && (int) $one('SELECT COUNT(*) FROM anaa_runoff_votes WHERE user_id = ?', [$uid(1)]) === 0 && $revCount() === 5);
    $swept = $vi->sweep($at('2095-02-12 12:00:00'));
    $check('a second sweep finds nothing', $swept['processed'] === 0 && $swept['failed'] === 0 && $revCount() === 5);
    $check('the sweep\'s audit row has no human actor',
        (int) $one("SELECT COUNT(*) FROM admin_audit_logs WHERE action = 'anaa.votes.invalidated' AND resource_id = ? AND actor_user_id IS NULL", [(string) $edId]) >= 1);
    $check('every revision is still there as evidence', $revCount() === 5 && count($rs->view($edId)['revisions']) === 5);

    // ---- A completed edition is never touched -------------------------------------------------------
    // A completed edition can no longer go back to Voting (the database refuses it), so this part uses
    // an edition of its own, with one member who has voted and is then banned.
    $sql('UPDATE anaa_editions SET is_active = NULL WHERE id = ?', [$edId]);
    $fx2 = anaaVotingFixture($pdo, $actor, 2093, 3, 'anaa-res2.invalid', 'zz-res2');
    $ed2 = $fx2['edition_id'];
    [$slug2] = array_keys($fx2['categories']);
    $v->submit($fx2['voters'][0], [$slug2 => $fx2['nominees'][$slug2][0]], $at('2093-02-01 10:00:00'));
    $voter2 = (int) $fx2['voters'][0]['id'];
    $votes2 = fn (): int => (int) $one('SELECT COUNT(*) FROM anaa_votes WHERE user_id = ?', [$voter2]);
    $revisions2 = fn (): int => (int) $one('SELECT COUNT(*) FROM anaa_result_revisions WHERE edition_id = ?', [$ed2]);
    $sql('UPDATE users SET banned_at = ? WHERE id = ?', ['2093-01-05 00:00:00', $voter2]);
    $sql("UPDATE anaa_editions SET phase = 'winners' WHERE id = ?", [$ed2]);
    $r = $vi->invalidateForBannedMember($voter2, null, $at('2093-02-06 12:00:00'));
    $check('once winners are published, a ban changes nothing',
        $r['status'] === 'ignored' && $r['reason'] === 'not_running'
        && $votes2() === 1 && $revisions2() === 0
        && (int) $one('SELECT COUNT(*) FROM anaa_vote_invalidations WHERE user_id = ?', [$voter2]) === 0);
    $sql("UPDATE anaa_editions SET phase = 'archived' WHERE id = ?", [$ed2]);
    $r = $vi->invalidateForBannedMember($voter2, null, $at('2093-02-06 12:00:00'));
    $check('and the same for an archived edition', $r['reason'] === 'not_running' && $votes2() === 1);
    $r = $rs->calculate($ed2, $actor, $at('2093-02-06 12:00:00'));
    $check('results cannot be recalculated after winners (409)', $r['success'] === false && $r['status'] === 409);
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

$left = (int) $pdo->query('SELECT COUNT(*) FROM anaa_editions WHERE award_year IN (2095, 2093)')->fetchColumn()
    + (int) $pdo->query("SELECT COUNT(*) FROM users WHERE email LIKE '%@anaa-res.invalid' OR email LIKE '%@anaa-res2.invalid'")->fetchColumn();
$check('everything was rolled back', $left === 0);

echo PHP_EOL . "Passed: {$pass}, Failed: {$fail}" . PHP_EOL;
exit($fail === 0 ? 0 : 1);