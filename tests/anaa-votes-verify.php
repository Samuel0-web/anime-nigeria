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
use App\Models\AnaaVote;
use App\Services\Awards\DailyWindow;
use App\Services\Awards\AwardsException;
use App\Services\Awards\EditionService;
use App\Services\Awards\VotingService;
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

$sql = function (string $statement, array $params = []) use ($pdo): void {
    $pdo->prepare($statement)->execute($params);
};
$one = function (string $statement, array $params = []) use ($pdo): mixed {
    $stmt = $pdo->prepare($statement);
    $stmt->execute($params);
    return $stmt->fetchColumn();
};
$refuses = function (string $statement, array $params = []) use ($pdo): bool {
    try {
        $pdo->prepare($statement)->execute($params);
        return false;
    } catch (PDOException) {
        return true;
    }
};
$at = static fn (string $time): DateTimeImmutable => DailyWindow::parse($time);

$pdo->beginTransaction();

try {
    $sql('UPDATE anaa_editions SET is_active = NULL WHERE is_active = 1');
    $fx = anaaVotingFixture($pdo, $actor, 2096, 5, 'anaa-vote.invalid', 'zz-vote');
    $e = EditionService::make();
    $v = VotingService::make();
    $edId = $fx['edition_id'];
    [$slugA, $slugB] = array_keys($fx['categories']);
    $catA = $fx['categories'][$slugA];
    $catB = $fx['categories'][$slugB];
    $nomA = $fx['nominees'][$slugA];
    $nomB = $fx['nominees'][$slugB];
    $voters = $fx['voters'];
    $rows = fn (int $userId, int $categoryId): int => (int) $one('SELECT COUNT(*) FROM anaa_votes WHERE user_id = ? AND category_id = ?', [$userId, $categoryId]);
    $uid = static fn (int $i): int => (int) $voters[$i]['id'];

    $check('the fixture reaches the Voting phase with a two-nominee ballot per category',
        $e->get($edId)['phase'] === 'voting' && count($nomA) === 2 && count($nomB) === 2);

    // ================= The daily window =================
    $r = $v->submit($voters[0], [$slugA => $nomA[0]], $at('2096-01-31 12:00:00'));
    $check('before the period opens: refused with the opening time',
        $r['success'] === false && $r['status'] === 409 && $r['next_opens_at'] === '2096-02-01T06:00:00Z');
    $r = $v->submit($voters[0], [$slugA => $nomA[0]], $at('2096-02-01 05:59:59'));
    $check('05:59:59 on the first day is still closed', $r['success'] === false && $r['status'] === 409);

    $r = $v->submit($voters[0], [$slugA => $nomA[0]], $at('2096-02-01 06:00:00'));
    $check('06:00:00 accepts the vote',
        $r['success'] === true && $r['accepted'] === 1 && $r['day'] === '2096-02-01'
        && $r['results'][$slugA]['status'] === 'accepted' && $rows($uid(0), $catA) === 1
        && $one('SELECT vote_day FROM anaa_votes WHERE user_id = ? AND category_id = ?', [$uid(0), $catA]) === '2096-02-01');
    $r = $v->submit($voters[0], [$slugA => $nomA[0]], $at('2096-02-01 08:00:00'));
    $check('the same request replayed is a harmless success with no second row',
        $r['success'] === true && $r['accepted'] === 0 && $r['results'][$slugA]['status'] === 'duplicate' && $rows($uid(0), $catA) === 1);
    $r = $v->submit($voters[0], [$slugA => $nomA[1]], $at('2096-02-01 09:00:00'));
    $check('a different nominee in the same category the same day is refused (409) and names the locked choice',
        $r['success'] === false && $r['status'] === 409 && $r['results'][$slugA]['status'] === 'locked'
        && $r['results'][$slugA]['nominee'] === $nomA[0] && $rows($uid(0), $catA) === 1);
    $r = $v->submit($voters[0], [$slugA => $nomA[1], $slugB => $nomB[0]], $at('2096-02-01 09:30:00'));
    $check('another category in the same batch is not locked by the first',
        $r['success'] === true && $r['accepted'] === 1 && $r['results'][$slugA]['status'] === 'locked'
        && $r['results'][$slugB]['status'] === 'accepted' && $rows($uid(0), $catA) === 1 && $rows($uid(0), $catB) === 1);
    $r = $v->submit($voters[1], [$slugA => $nomA[0]], $at('2096-02-01 10:00:00'));
    $check('another member can vote on the same day', $r['success'] === true && $r['accepted'] === 1);
    $r = $v->submit($voters[0], [$slugB => $nomB[1]], $at('2096-02-01 23:59:59'));
    $check('23:59:59 is still the same UTC day, so still locked', $r['success'] === false && $r['results'][$slugB]['status'] === 'locked');
    $r = $v->submit($voters[0], [$slugA => $nomA[0]], $at('2096-02-02 00:00:00'));
    $check('00:00:00 is between windows: refused with the next opening',
        $r['success'] === false && $r['status'] === 409 && $r['next_opens_at'] === '2096-02-02T06:00:00Z');
    $r = $v->submit($voters[0], [$slugA => $nomA[0]], $at('2096-02-02 05:59:59'));
    $check('05:59:59 is still closed', $r['success'] === false && $r['status'] === 409);
    $r = $v->submit($voters[0], [$slugA => $nomA[0]], $at('2096-02-02 06:00:00'));
    $check('the next UTC day accepts a new vote as a separate record',
        $r['success'] === true && $r['day'] === '2096-02-02' && $rows($uid(0), $catA) === 2);

    $tally = (new AnaaVote($pdo))->tally($edId);
    $check('votes count cumulatively while a repeat voter counts once',
        ($tally[$nomA[0]] ?? null) === ['votes' => 3, 'voters' => 2]);

    // ================= Who and what =================
    $sql('INSERT INTO users (fullname, email, email_verified_at, banned_at) VALUES (?, ?, ?, ?)',
        ['Banned', 'banned-' . bin2hex(random_bytes(3)) . '@anaa-vote.invalid', '2026-01-01 00:00:00', '2026-01-01 00:00:00']);
    $banned = $pdo->query('SELECT * FROM users WHERE id = ' . (int) $pdo->lastInsertId())->fetch();
    $sql('INSERT INTO users (fullname, email, email_verified_at, suspended_until) VALUES (?, ?, ?, ?)',
        ['Suspended', 'susp-' . bin2hex(random_bytes(3)) . '@anaa-vote.invalid', '2026-01-01 00:00:00', '2099-01-01 00:00:00']);
    $suspended = $pdo->query('SELECT * FROM users WHERE id = ' . (int) $pdo->lastInsertId())->fetch();
    $r = $v->submit($banned, [$slugA => $nomA[0]], $at('2096-02-02 10:00:00'));
    $check('a banned member is refused (403)', $r['success'] === false && $r['status'] === 403);
    $r = $v->submit($suspended, [$slugA => $nomA[0]], $at('2096-02-02 10:00:00'));
    $check('a suspended member is refused (403)', $r['success'] === false && $r['status'] === 403);

    $stale = $voters[4]; // loaded before the ban, as a session row would be
    $sql('UPDATE users SET banned_at = ? WHERE id = ?', ['2096-01-01 00:00:00', $uid(4)]);
    $r = $v->submit($stale, [$slugA => $nomA[0]], $at('2096-02-02 10:00:00'));
    $check('a ban that happened after the request began is still caught inside the transaction',
        $r['success'] === false && $r['status'] === 403 && $rows($uid(4), $catA) === 0);

    $r = $v->submit($voters[2], ['no-such-category' => $nomA[0]], $at('2096-02-02 10:00:00'));
    $check('an unknown category is refused', $r['success'] === false && $r['status'] === 422 && $r['results']['no-such-category']['status'] === 'invalid');
    $r = $v->submit($voters[2], [$slugA => $nomB[0]], $at('2096-02-02 10:00:00'));
    $check("another category's nominee id is refused", $r['success'] === false && $r['results'][$slugA]['status'] === 'invalid' && $rows($uid(2), $catA) === 0);
    $r = $v->submit($voters[2], [$slugA => 999999999], $at('2096-02-02 10:00:00'));
    $check('an unknown nominee id is refused', $r['success'] === false && $r['results'][$slugA]['status'] === 'invalid');
    $r = $v->submit($voters[2], [$slugA => 'abc'], $at('2096-02-02 10:00:00'));
    $check('a malformed nominee id is refused', $r['success'] === false && $r['results'][$slugA]['status'] === 'invalid');

    foreach (['an empty request' => [], 'a list instead of an object' => [1, 2], 'a bad slug' => ['Bad Slug' => 1],
        'not an array' => 'x', 'too many categories' => array_fill_keys(array_map(fn ($i) => "c{$i}", range(1, 51)), 1)] as $name => $payload) {
        $r = $v->submit($voters[2], $payload, $at('2096-02-02 10:00:00'));
        $check("rejected: {$name}", $r['success'] === false && $r['status'] === 422);
    }

    $r = $v->submit($voters[2], [$slugB => $nomB[0], $slugA => $nomA[1]], $at('2096-02-02 10:00:00'));
    $check('categories sent in reverse order are both recorded', $r['success'] === true && $r['accepted'] === 2
        && $rows($uid(2), $catA) === 1 && $rows($uid(2), $catB) === 1);
    $r = $v->submit($voters[3], [$slugA => $nomA[0], 'no-such' => 1], $at('2096-02-02 10:00:00'));
    $check('a mixed batch records the valid category and reports the invalid one',
        $r['success'] === true && $r['accepted'] === 1 && $r['results']['no-such']['status'] === 'invalid');

    $sql("UPDATE anaa_editions SET phase = 'nominations' WHERE id = ?", [$edId]);
    $r = $v->submit($voters[3], [$slugB => $nomB[0]], $at('2096-02-03 10:00:00'));
    $check('voting is refused when the edition is not in the voting phase (409)', $r['success'] === false && $r['status'] === 409);
    $sql("UPDATE anaa_editions SET phase = 'voting' WHERE id = ?", [$edId]);
    $sql('UPDATE anaa_editions SET is_active = NULL WHERE id = ?', [$edId]);
    $r = $v->submit($voters[3], [$slugB => $nomB[0]], $at('2096-02-03 10:00:00'));
    $check('voting is refused without an active edition (409)', $r['success'] === false && $r['status'] === 409);
    $sql('UPDATE anaa_editions SET is_active = 1 WHERE id = ?', [$edId]);

    $r = $v->status($voters[0], $at('2096-02-02 10:00:00'));
    $check("status() reports today's locked categories for this member",
        $r['success'] === true && $r['day'] === '2096-02-02' && $r['voted_today'] === [$slugA => $nomA[0]]
        && $r['edition']['phase'] === 'voting' && $r['edition']['status'] === 'active' && $r['window']['accepting'] === true);
    $r = $v->status($voters[1], $at('2096-02-03 10:00:00'));
    $check('status() is scoped to the member and the day', $r['voted_today'] === []);
    $sql('UPDATE anaa_editions SET is_active = NULL WHERE id = ?', [$edId]);
    $check('status() copes with no active edition', $v->status($voters[0], $at('2096-02-03 10:00:00'))['edition'] === null);
    $sql('UPDATE anaa_editions SET is_active = 1 WHERE id = ?', [$edId]);

    // ================= Closing voting early =================
    $reason = 'The community has settled and voting has gone quiet.';
    $r = $v->prepareCloseEarly($edId, ['id' => $uid(0), 'role' => 'member'], ['reason' => $reason], $at('2096-02-03 10:00:00'));
    $check('a member cannot close voting', isset($r['errors']['permission']));
    $r = $v->prepareCloseEarly($edId, $actor, ['reason' => 'short'], $at('2096-02-03 10:00:00'));
    $check('closing early needs a reason of at least 10 characters', isset($r['errors']['reason']));
    $r = $v->prepareCloseEarly($edId, $actor, ['reason' => str_repeat('x', 501)], $at('2096-02-03 10:00:00'));
    $check('and at most 500', isset($r['errors']['reason']));
    $r = $v->prepareCloseEarly($edId, $actor, ['reason' => $reason], $at('2096-01-31 10:00:00'));
    $check('voting that has not opened cannot be closed early', isset($r['errors']['edition']));
    $prepared = $v->prepareCloseEarly($edId, $actor, ['reason' => $reason], $at('2096-02-03 10:00:00'));
    $check('a running period can be closed early with a reason', isset($prepared['context']));
    $v->commitCloseEarly($prepared['context'], $actor, $at('2096-02-03 10:00:00'));
    $window = $pdo->query("SELECT closed_early_at, closed_early_reason FROM anaa_phase_windows WHERE edition_id = {$edId} AND phase = 'voting'")->fetch();
    $check('the close time and reason are stored', $window['closed_early_at'] === '2096-02-03 10:00:00' && $window['closed_early_reason'] === $reason);
    $check('closing early calculates nothing and does not change the phase',
        $e->get($edId)['phase'] === 'voting'
        && (int) $one('SELECT COUNT(*) FROM anaa_result_revisions WHERE edition_id = ?', [$edId]) === 0
        && (int) $one('SELECT COUNT(*) FROM anaa_winners WHERE edition_id = ?', [$edId]) === 0);
    $closedWindow = $pdo->query("SELECT * FROM anaa_phase_windows WHERE edition_id = {$edId} AND phase = 'voting'")->fetch();
    $check('the status is now awaiting_review',
        PhaseStatus::derive('voting', $closedWindow, $at('2096-02-03 11:00:00'))['status'] === 'awaiting_review');
    $r = $v->submit($voters[3], [$slugB => $nomB[0]], $at('2096-02-03 11:00:00'));
    $check('votes after the early close are refused (409)', $r['success'] === false && $r['status'] === 409);
    $r = $v->prepareCloseEarly($edId, $actor, ['reason' => $reason], $at('2096-02-03 11:00:00'));
    $check('closing twice is refused', isset($r['errors']['edition']));

    try {
        $v->commitCloseEarly($prepared['context'], $actor, $at('2096-02-03 11:00:00'));
        $again = false;
    } catch (AwardsException $x) {
        $again = $x->statusCode() === 409;
    }

    $check('and refused again under the lock (409)', $again);

    // ================= Database guarantees =================
    $vote = 'INSERT INTO anaa_votes (edition_id, category_id, official_nominee_id, user_id, vote_day) VALUES (?, ?, ?, ?, ?)';
    $check('the database refuses a vote for a nominee of another category', $refuses($vote, [$edId, $catA, $nomB[0], $uid(3), '2096-02-04']));
    $check('the database refuses a second vote for a member, category and day', $refuses($vote, [$edId, $catA, $nomA[0], $uid(0), '2096-02-01']));
    $check('a nominee that has votes cannot be deleted', $refuses('DELETE FROM anaa_official_nominees WHERE id = ?', [$nomA[0]]));

    $sql('DELETE FROM users WHERE id = ?', [$uid(1)]);
    $kept = (int) $one('SELECT COUNT(*) FROM anaa_votes WHERE user_id IS NULL AND official_nominee_id = ?', [$nomA[0]]);
    $check('purging an account keeps its votes (user_id becomes NULL) and totals do not change',
        $kept === 1 && (new AnaaVote($pdo))->tally($edId)[$nomA[0]]['votes'] === 4);

    $sql("INSERT INTO anaa_result_revisions (edition_id, revision, reason) VALUES (?, 1, 'initial')", [$edId]);
    $revId = (int) $pdo->lastInsertId();
    $check('a revision number is unique per edition', $refuses("INSERT INTO anaa_result_revisions (edition_id, revision, reason) VALUES (?, 1, 'initial')", [$edId]));

    $runoff = 'INSERT INTO anaa_runoffs (edition_id, category_id, first_day, last_day, opens_at, closes_at, voter_scope, trigger_revision_id, start_reason)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)';
    $sql($runoff, [$edId, $catA, '2096-02-07', '2096-02-09', '2096-02-07 06:00:00', '2096-02-10 00:00:00', 'all_members', $revId, 'Tie for first place.']);
    $runoffId = (int) $pdo->lastInsertId();
    $check('a category can have only one runoff',
        $refuses($runoff, [$edId, $catA, '2096-02-11', '2096-02-12', '2096-02-11 06:00:00', '2096-02-13 00:00:00', 'all_members', $revId, 'Again.']));

    $ballot = 'INSERT INTO anaa_runoff_nominees (runoff_id, category_id, official_nominee_id, original_votes) VALUES (?, ?, ?, ?)';
    $sql($ballot, [$runoffId, $catA, $nomA[0], 3]);
    $sql($ballot, [$runoffId, $catA, $nomA[1], 3]);
    $check('a runoff ballot cannot hold a nominee from another category', $refuses($ballot, [$runoffId, $catA, $nomB[0], 0]));
    $check("a runoff ballot cannot be filed under another category's id", $refuses($ballot, [$runoffId, $catB, $nomB[0], 0]));

    $runoffVote = 'INSERT INTO anaa_runoff_votes (edition_id, runoff_id, official_nominee_id, user_id, vote_day) VALUES (?, ?, ?, ?, ?)';
    $sql($runoffVote, [$edId, $runoffId, $nomA[0], $uid(2), '2096-02-07']);
    $check('a runoff vote cannot name someone who is not on the runoff ballot', $refuses($runoffVote, [$edId, $runoffId, $nomB[0], $uid(3), '2096-02-07']));
    $check('a member gets one runoff vote per day', $refuses($runoffVote, [$edId, $runoffId, $nomA[1], $uid(2), '2096-02-07']));
    $sql($runoffVote, [$edId, $runoffId, $nomA[1], $uid(2), '2096-02-08']);
    $check('a runoff vote on another day is a separate record', (int) $one('SELECT COUNT(*) FROM anaa_runoff_votes WHERE runoff_id = ?', [$runoffId]) === 2);
    $check('runoff votes are stored apart: the original tally is untouched',
        (new AnaaVote($pdo))->tally($edId)[$nomA[0]]['votes'] === 4);
    $check('a runoff nominee that has runoff votes cannot be deleted', $refuses('DELETE FROM anaa_runoff_nominees WHERE runoff_id = ? AND official_nominee_id = ?', [$runoffId, $nomA[0]]));

    $result = 'INSERT INTO anaa_results (revision_id, category_id, stage, official_nominee_id, votes, distinct_voters, rank_position, percent)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)';
    $sql($result, [$revId, $catA, 'original', $nomA[0], 4, 2, 1, 80.00]);
    $check('a nominee has one result row per revision and stage', $refuses($result, [$revId, $catA, 'original', $nomA[0], 4, 2, 1, 80.00]));
    $sql($result, [$revId, $catA, 'runoff', $nomA[0], 1, 1, 1, 50.00]);
    $check('but may have both an original and a runoff row', (int) $one('SELECT COUNT(*) FROM anaa_results WHERE revision_id = ?', [$revId]) === 2);

    $winner = 'INSERT INTO anaa_winners (edition_id, category_id, official_nominee_id, nominee_title, category_name, category_slug,
        category_accent, award_year, resolution_method, revision_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
    $sql($winner, [$edId, $catA, $nomA[0], 'ZZ Fx One', 'ZZ VOTE A', $slugA, 'gold', 2096, 'votes', $revId]);
    $check('a category can never have a second winner (no joint winners)', $refuses($winner, [$edId, $catA, $nomA[1], 'ZZ Fx Two', 'ZZ VOTE A', $slugA, 'gold', 2096, 'votes', $revId]));
    $check('a winner cannot be a nominee of another category', $refuses($winner, [$edId, $catB, $nomA[0], 'ZZ Fx One', 'ZZ VOTE B', $slugB, 'gold', 2096, 'votes', $revId]));

    $invalidation = 'INSERT INTO anaa_vote_invalidations (edition_id, user_id, ban_marker) VALUES (?, ?, ?)';
    $sql($invalidation, [$edId, $uid(4), '2096-01-01 00:00:00']);
    $check('a ban is recorded once per edition, member and ban', $refuses($invalidation, [$edId, $uid(4), '2096-01-01 00:00:00']));
    $check('a later, different ban is a new event', !$refuses($invalidation, [$edId, $uid(4), '2096-03-01 00:00:00']));
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

$left = (int) $pdo->query('SELECT COUNT(*) FROM anaa_editions WHERE award_year = 2096')->fetchColumn()
    + (int) $pdo->query("SELECT COUNT(*) FROM users WHERE email LIKE '%@anaa-vote.invalid'")->fetchColumn();
$check('everything was rolled back', $left === 0);

echo PHP_EOL . "Passed: {$pass}, Failed: {$fail}" . PHP_EOL;
exit($fail === 0 ? 0 : 1);