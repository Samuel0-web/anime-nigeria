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
use App\Services\AuditService;
use App\Services\Awards\DailyWindow;
use App\Services\Awards\EditionService;
use App\Services\Awards\ResultsService;
use App\Services\Awards\RunoffService;
use App\Services\Awards\VoteIntegrityService;
use App\Services\Awards\VotingService;
use App\Services\Awards\WinnersService;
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

// ---- Registration: scopes and audit actions -----------------------------------------------------
$stepUp = StepUpService::make();

foreach (['anaa.runoffs.start', 'anaa.runoffs.review', 'anaa.fallback.confirm', 'anaa.results.confirm', 'anaa.winners.publish'] as $scope) {
    $check("step-up scope {$scope}: admins and moderators only, flagged for the Anime Awards notice",
        $stepUp->scope($scope, ['role' => 'moderator']) !== null && $stepUp->scope($scope, ['role' => 'admin']) !== null
        && $stepUp->scope($scope, ['role' => 'member']) === null && ($stepUp->scope($scope, ['role' => 'admin'])['notice'] ?? '') === 'award');
}

foreach (['anaa.runoffs.started', 'anaa.runoff.reviewed', 'anaa.fallback.recorded', 'anaa.fallback.confirmed', 'anaa.results.confirmed', 'anaa.winners.published'] as $action) {
    $definition = AuditService::actions()['actions'][$action] ?? null;
    $check("audit action {$action} is registered on the edition and allows a reason",
        $definition !== null && $definition['resource'] === 'anaa_edition' && in_array('reason', $definition['metadata'], true));
}

$pdo->beginTransaction();

try {
    $sql('UPDATE anaa_editions SET is_active = NULL WHERE is_active = 1');

    // ======================================================================================
    // Scenario 1: a tie, a runoff, a tied runoff, the fallback, confirmation and publishing
    // ======================================================================================
    $fx = anaaVotingFixture($pdo, $actor, 2093, 5, 'anaa-fin.invalid', 'zz-fin');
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
    $rn = RunoffService::make();
    $ws = WinnersService::make();

    $v->submit($voters[0], [$slugA => $nomA[0], $slugB => $nomB[0]], $at('2093-02-01 10:00:00'));
    $v->submit($voters[1], [$slugA => $nomA[0], $slugB => $nomB[1]], $at('2093-02-01 10:00:00'));
    $v->submit($voters[2], [$slugA => $nomA[1]], $at('2093-02-01 10:00:00'));

    $closed = $at('2093-02-06 12:00:00');
    $r = $ws->readiness($edId, $closed);
    $check('before the results are calculated, readiness says so', $r['success'] === true && $r['revision'] === null && $r['can_confirm'] === false);
    $r = $rn->prepareStart($edId, $actor, ['reason' => 'Category B finished tied for first.', 'revision' => 1], $closed);
    $check('runoffs cannot start before the results are calculated', $has($r, 'edition'));

    $r = $rs->calculate($edId, $actor, $closed);
    $check('revision 1: category A has a winner, category B is tied', $r['success'] === true && $r['revision'] === 1 && $r['ties'] === 1);
    $rev1 = (int) $one('SELECT id FROM anaa_result_revisions WHERE edition_id = ? AND revision = 1', [$edId]);
    $rev1Rows = $pdo->query("SELECT * FROM anaa_results WHERE revision_id = {$rev1} ORDER BY id")->fetchAll();

    $r = $ws->prepareConfirmResults($edId, $actor, ['revision' => 1, 'acknowledge' => []], $closed);
    $check('a tied category blocks confirmation until a runoff is held', $has($r, $slugB) && !$has($r, $slugA));

    // ---- Starting the runoff -----------------------------------------------------------------
    $start = ['reason' => 'Category B finished tied for first place.', 'revision' => 1];
    $r = $rn->prepareStart($edId, $member, $start, $closed);
    $check('a member cannot start runoffs', $has($r, 'permission'));
    $r = $rn->prepareStart($edId, $actor, ['reason' => 'short', 'revision' => 1], $closed);
    $check('starting runoffs needs a reason of at least 10 characters', $has($r, 'reason'));
    $r = $rn->prepareStart($edId, $actor, ['reason' => str_repeat('x', 501), 'revision' => 1], $closed);
    $check('and at most 500', $has($r, 'reason'));
    $r = $rn->prepareStart($edId, $actor, ['reason' => $start['reason'], 'revision' => 9], $closed);
    $check('a stale revision number is refused', $has($r, 'edition'));
    $r = $rn->prepareStart($edId, $actor, $start, $at('2093-02-03 12:00:00'));
    $check('runoffs cannot start while voting is open', $has($r, 'edition'));

    $prepared = $rn->prepareStart($edId, $actor, $start, $closed);
    $check('a valid request is accepted', isset($prepared['context']));
    $rn->commitStart($prepared['context'], $actor, $closed);
    $runoff = $pdo->query("SELECT * FROM anaa_runoffs WHERE edition_id = {$edId}")->fetchAll();
    $check('a runoff exists only for the tied category, from 06:00 UTC the next day for three days',
        count($runoff) === 1 && (int) $runoff[0]['category_id'] === $catB && $runoff[0]['first_day'] === '2093-02-07'
        && $runoff[0]['last_day'] === '2093-02-09' && $runoff[0]['opens_at'] === '2093-02-07 06:00:00'
        && $runoff[0]['closes_at'] === '2093-02-10 00:00:00' && $runoff[0]['voter_scope'] === 'all_members'
        && $runoff[0]['start_reason'] === $start['reason']);
    $runoffId = (int) $runoff[0]['id'];
    $ballot = $pdo->query("SELECT official_nominee_id, original_votes FROM anaa_runoff_nominees WHERE runoff_id = {$runoffId} ORDER BY official_nominee_id")->fetchAll();
    $check('only the two tied nominees are on the ballot, with their original counts',
        count($ballot) === 2 && (int) $ballot[0]['original_votes'] === 1 && (int) $ballot[1]['original_votes'] === 1);
    $r = $rn->prepareStart($edId, $actor, $start, $closed);
    $check('starting again finds nothing to start', $has($r, 'edition'));

    // ---- Voting in the runoff ----------------------------------------------------------------
    $r = $rn->submit($voters[2], [$slugB => $nomB[0]], $at('2093-02-06 12:00:00'));
    $check('before the runoff opens: refused', $r['success'] === false && $r['status'] === 409 && $r['results'][$slugB]['status'] === 'closed');
    $r = $rn->submit($voters[2], [$slugB => $nomB[0]], $at('2093-02-07 05:59:59'));
    $check('05:59:59 on the first day is still closed', $r['success'] === false);
    $r = $rn->submit($voters[2], [$slugB => $nomB[0]], $at('2093-02-07 06:00:00'));
    $check('06:00:00 accepts a runoff vote', $r['success'] === true && $r['accepted'] === 1 && $r['day'] === '2093-02-07');
    $r = $rn->submit($voters[3], [$slugB => $nomB[1]], $at('2093-02-07 10:00:00'));
    $check('another member votes the same day', $r['success'] === true);
    $r = $rn->submit($voters[2], [$slugB => $nomB[0]], $at('2093-02-07 11:00:00'));
    $check('the same request replayed is harmless', $r['success'] === true && $r['results'][$slugB]['status'] === 'duplicate');
    $r = $rn->submit($voters[2], [$slugB => $nomB[1]], $at('2093-02-07 12:00:00'));
    $check('a different nominee the same day is refused (409)', $r['success'] === false && $r['status'] === 409 && $r['results'][$slugB]['status'] === 'locked');
    $r = $rn->submit($voters[2], [$slugA => $nomA[0]], $at('2093-02-07 12:00:00'));
    $check('a category without a runoff is refused', $r['success'] === false && $r['results'][$slugA]['status'] === 'invalid');
    $r = $rn->submit($voters[4], [$slugB => $nomA[0]], $at('2093-02-07 12:00:00'));
    $check('a nominee that is not on the runoff ballot is refused', $r['success'] === false && $r['results'][$slugB]['status'] === 'invalid');
    $r = $rn->submit($voters[2], [$slugB => $nomB[0]], $at('2093-02-08 02:00:00'));
    $check('between daily windows is refused with the next opening', $r['success'] === false && $r['next_opens_at'] === '2093-02-08T06:00:00Z');
    $rn->submit($voters[2], [$slugB => $nomB[0]], $at('2093-02-08 10:00:00'));
    $rn->submit($voters[3], [$slugB => $nomB[1]], $at('2093-02-08 10:00:00'));
    $check('votes accumulate across days as separate records',
        (int) $one('SELECT COUNT(*) FROM anaa_runoff_votes WHERE runoff_id = ? AND user_id = ?', [$runoffId, $uid(2)]) === 2);

    $sql("UPDATE anaa_runoffs SET voter_scope = 'original_voters' WHERE id = ?", [$runoffId]);
    $nine = $at('2093-02-09 10:00:00');
    $r = $rn->submit($voters[4], [$slugB => $nomB[0]], $nine);
    $check('original_voters: a member who never voted is refused', $r['success'] === false && $r['results'][$slugB]['status'] === 'invalid');
    $r = $rn->submit($voters[2], [$slugB => $nomB[0]], $nine);
    $check('original_voters: a member who voted only in another category is refused', $r['success'] === false);
    $r = $rn->submit($voters[0], [$slugB => $nomB[0]], $nine);
    $r2 = $rn->submit($voters[1], [$slugB => $nomB[1]], $nine);
    $check('original_voters: members who voted in this category are accepted', $r['success'] === true && $r2['success'] === true);
    $status = $rn->status($voters[0], $nine);
    $check('status() shows the runoff, its ballot and what this member did today',
        $status['success'] === true && count($status['runoffs']) === 1 && $status['runoffs'][0]['slug'] === $slugB
        && $status['runoffs'][0]['voted_today'] === $nomB[0] && $status['runoffs'][0]['accepting'] === true
        && $status['runoffs'][0]['eligible'] === true && count($status['runoffs'][0]['ballot']) === 2);
    $check('another member sees themselves as not eligible', $rn->status($voters[4], $nine)['runoffs'][0]['eligible'] === false);
    $r = $rn->submit($voters[0], [$slugB => $nomB[0]], $at('2093-02-10 00:00:00'));
    $check('after the last day the runoff is closed', $r['success'] === false && $r['results'][$slugB]['status'] === 'closed');
    $check('runoff votes never touch the original totals', (new AnaaVote($pdo))->tally($edId)[$nomA[0]]['votes'] === 2
        && (int) $one('SELECT COUNT(*) FROM anaa_votes WHERE category_id = ?', [$catB]) === 2);

    // ---- Calculating after the runoff --------------------------------------------------------
    $r = $rs->calculateAfterRunoffs($edId, $actor, $at('2093-02-08 12:00:00'));
    $check('results cannot be recalculated while a runoff is open (409)', $r['success'] === false && $r['status'] === 409);
    $r = $ws->prepareConfirmResults($edId, $actor, ['revision' => 1, 'acknowledge' => []], $at('2093-02-08 12:00:00'));
    $check('confirmation is blocked while a runoff is open', $has($r, $slugB) && str_contains($r['errors'][$slugB], 'still open'));

    $after = $at('2093-02-10 12:00:00');
    $r = $ws->prepareConfirmResults($edId, $actor, ['revision' => 1, 'acknowledge' => []], $after);
    $check('after the runoff closes, confirmation still needs the runoff results calculated', $has($r, $slugB) && str_contains($r['errors'][$slugB], 'Calculate'));
    $r = $rs->calculateAfterRunoffs($edId, $member, $after);
    $check('a member cannot calculate (403)', $r['success'] === false && $r['status'] === 403);
    $r = $rs->calculateAfterRunoffs($edId, $actor, $after);
    $check('the runoff results become revision 2', $r['success'] === true && $r['revision'] === 2);
    $r = $rs->calculateAfterRunoffs($edId, $actor, $after);
    $check('calculating again is harmless', ($r['already_calculated'] ?? false) === true
        && (int) $one('SELECT COUNT(*) FROM anaa_result_revisions WHERE edition_id = ?', [$edId]) === 2);

    $rev2 = (int) $one('SELECT id FROM anaa_result_revisions WHERE edition_id = ? AND revision = 2', [$edId]);
    $cat2 = $pdo->query("SELECT * FROM anaa_result_categories WHERE revision_id = {$rev2} AND category_id = {$catB}")->fetch();
    $check('revision 2: still tied after the runoff (3 votes each), no leader, not flagged',
        $cat2['outcome'] === 'runoff_tie' && $cat2['leader_nominee_id'] === null && (int) $cat2['needs_review'] === 0);
    $runoffRows = $pdo->query("SELECT votes FROM anaa_results WHERE revision_id = {$rev2} AND stage = 'runoff' ORDER BY official_nominee_id")->fetchAll();
    $check('the runoff stage is stored separately from the original stage',
        count($runoffRows) === 2 && (int) $runoffRows[0]['votes'] === 3 && (int) $runoffRows[1]['votes'] === 3
        && (int) $one("SELECT COUNT(*) FROM anaa_results WHERE revision_id = ? AND stage = 'original'", [$rev2]) === 4);

    $r = $rn->prepareReview($edId, $actor, ['category' => $slugB, 'decision' => 'void', 'reason' => 'Trying to cancel the runoff.', 'revision' => 2], $after);
    $check('a runoff cannot be voided when the original results are tied (no single leader)', $has($r, 'edition') && str_contains($r['errors']['edition'], 'single leader'));
    $r = $rn->prepareReview($edId, $actor, ['category' => $slugB, 'decision' => 'maybe', 'reason' => 'Trying something odd.', 'revision' => 2], $after);
    $check('a review decision must be keep or void', $has($r, 'decision'));

    // ---- The fallback --------------------------------------------------------------------------
    $r = $ws->prepareConfirmResults($edId, $actor, ['revision' => 2, 'acknowledge' => []], $after);
    $check('a runoff tie blocks confirmation until the fallback is recorded', $has($r, $slugB) && str_contains($r['errors'][$slugB], 'fallback'));

    $fb = ['category' => $slugB, 'nominee' => $nomB[1], 'reason' => 'The runoff tied. This nominee had the broader support.', 'revision' => 2];
    $r = $ws->recordFallback($edId, $member, $fb, $after);
    $check('a member cannot record a fallback (403)', $r['success'] === false && $r['status'] === 403);
    $r = $ws->recordFallback($edId, $actor, ['reason' => 'short'] + $fb, $after);
    $check('the fallback needs a reason of at least 10 characters', $r['success'] === false && isset($r['errors']['reason']));
    $r = $ws->recordFallback($edId, $actor, ['nominee' => $nomA[0]] + $fb, $after);
    $check('the selection must be one of the tied nominees', $r['success'] === false && isset($r['errors']['nominee']));
    $r = $ws->recordFallback($edId, $actor, ['revision' => 1] + $fb, $after);
    $check('a stale revision is refused (409)', $r['success'] === false && $r['status'] === 409);
    $r = $ws->recordFallback($edId, $actor, ['category' => $slugA] + $fb, $after);
    $check('a category that is not tied after a runoff has no fallback (409)', $r['success'] === false && $r['status'] === 409);
    $r = $ws->recordFallback($edId, $actor, $fb, $at('2093-02-08 12:00:00'));
    $check('no fallback while the runoff is open (409)', $r['success'] === false && $r['status'] === 409);
    $r = $ws->recordFallback($edId, $actor, $fb, $after);
    $check('a valid selection is recorded, unconfirmed', $r['success'] === true
        && (int) $one('SELECT selected_nominee_id FROM anaa_winner_resolutions WHERE edition_id = ?', [$edId]) === $nomB[1]
        && $one('SELECT confirmed_at FROM anaa_winner_resolutions WHERE edition_id = ?', [$edId]) === null);
    $check('recording the selection is audited', $audit('anaa.fallback.recorded', $edId) === 1);

    $r = $ws->prepareConfirmResults($edId, $actor, ['revision' => 2, 'acknowledge' => []], $after);
    $check('an unconfirmed selection still blocks confirmation', $has($r, $slugB) && str_contains($r['errors'][$slugB], 'Confirm the fallback'));
    $r = $ws->prepareConfirmFallback($edId, $actor, ['category' => $slugA, 'revision' => 2], $after);
    $check('a category with no selection cannot be confirmed', $has($r, 'edition'));
    $r = $ws->prepareConfirmFallback($edId, $member, ['category' => $slugB, 'revision' => 2], $after);
    $check('a member cannot confirm a selection', $has($r, 'permission'));
    $prepared = $ws->prepareConfirmFallback($edId, $actor, ['category' => $slugB, 'revision' => 2], $after);
    $check('a recorded selection can be confirmed', isset($prepared['context']));
    $out = $ws->commitConfirmFallback($prepared['context'], $actor, $after);
    $check('confirming stamps it and reports the reason for the audit trail',
        $one('SELECT confirmed_at FROM anaa_winner_resolutions WHERE edition_id = ?', [$edId]) !== null
        && $out['metadata']['nominee_id'] === $nomB[1] && str_contains($out['metadata']['reason'], 'broader support'));

    $r = $ws->recordFallback($edId, $actor, ['nominee' => $nomB[0]] + $fb, $after);
    $check('recording a different selection clears the confirmation', $r['success'] === true
        && $one('SELECT confirmed_at FROM anaa_winner_resolutions WHERE edition_id = ?', [$edId]) === null);
    $r = $ws->prepareConfirmResults($edId, $actor, ['revision' => 2, 'acknowledge' => []], $after);
    $check('and confirmation is blocked again', $has($r, $slugB));
    $prepared = $ws->prepareConfirmFallback($edId, $actor, ['category' => $slugB, 'revision' => 2], $after);
    $ws->commitConfirmFallback($prepared['context'], $actor, $after);
    $selected = $nomB[0];

    // ---- Confirming the results ----------------------------------------------------------------
    $r = $ws->preparePublish($edId, $actor, ['revision' => 2], $after);
    $check('winners cannot be published before the results are confirmed', $has($r, 'edition') && str_contains($r['errors']['edition'], 'Confirm'));
    $r = $ws->prepareConfirmResults($edId, $member, ['revision' => 2, 'acknowledge' => []], $after);
    $check('a member cannot confirm results', $has($r, 'permission'));
    $r = $ws->prepareConfirmResults($edId, $actor, ['revision' => 1, 'acknowledge' => []], $after);
    $check('a stale revision number cannot be confirmed', $has($r, 'edition'));
    $r = $ws->prepareConfirmResults($edId, $actor, ['revision' => 2, 'acknowledge' => [$slugA]], $after);
    $check('acknowledging a category that is not flagged is refused', $has($r, 'acknowledge'));
    $r = $ws->readiness($edId, $after);
    $check('readiness shows the way is clear', $r['can_confirm'] === true && $r['can_publish'] === false && $r['flagged'] === []);
    $prepared = $ws->prepareConfirmResults($edId, $actor, ['revision' => 2, 'acknowledge' => []], $after);
    $check('with nothing flagged and every winner determined, confirmation is accepted', isset($prepared['context']));
    $out = $ws->commitConfirmResults($prepared['context'], $actor, $after);
    $check('confirming stamps only revision 2', $out['metadata']['revision'] === 2
        && $one('SELECT confirmed_at FROM anaa_result_revisions WHERE id = ?', [$rev2]) !== null
        && $one('SELECT confirmed_at FROM anaa_result_revisions WHERE id = ?', [$rev1]) === null);
    $check('revision 1 is exactly as it was: the historical numbers are unchanged',
        $pdo->query("SELECT * FROM anaa_results WHERE revision_id = {$rev1} ORDER BY id")->fetchAll() === $rev1Rows);
    $r = $ws->prepareConfirmResults($edId, $actor, ['revision' => 2, 'acknowledge' => []], $after);
    $check('confirming twice is refused', $has($r, 'edition'));
    $r = $ws->recordFallback($edId, $actor, $fb, $after);
    $check('the fallback cannot be changed once the results are confirmed (409)', $r['success'] === false && $r['status'] === 409);

    // ---- Publishing ----------------------------------------------------------------------------
    $r = $ws->preparePublish($edId, $member, ['revision' => 2], $after);
    $check('a member cannot publish winners', $has($r, 'permission'));
    $r = $ws->preparePublish($edId, $actor, ['revision' => 1], $after);
    $check('a stale revision cannot be published', $has($r, 'edition'));
    $prepared = $ws->preparePublish($edId, $actor, ['revision' => 2], $after);
    $check('a confirmed revision with every winner determined can be published', isset($prepared['context']));
    $out = $ws->commitPublish($prepared['context'], $actor, $after);
    $check('two winners are published', $out['metadata']['categories'] === 2 && (int) $one('SELECT COUNT(*) FROM anaa_winners WHERE edition_id = ?', [$edId]) === 2);
    $wa = $pdo->query("SELECT * FROM anaa_winners WHERE category_id = {$catA}")->fetch();
    $wb = $pdo->query("SELECT * FROM anaa_winners WHERE category_id = {$catB}")->fetch();
    $check('category A: decided by votes', (int) $wa['official_nominee_id'] === $nomA[0] && $wa['resolution_method'] === 'votes');
    $check('category B: decided by the confirmed admin_selection', (int) $wb['official_nominee_id'] === $selected && $wb['resolution_method'] === 'admin_selection');
    $check('winner details are frozen: nominee title, category name, slug, accent and year',
        $wa['nominee_title'] !== '' && $wa['category_slug'] === $slugA && $wa['category_name'] === strtoupper($slugA)
        && $wa['category_accent'] === 'gold' && (int) $wa['award_year'] === 2093 && (int) $wa['revision_id'] === $rev2);
    $entryId = (int) $one('SELECT entry_id FROM anaa_official_nominees WHERE id = ?', [$nomA[0]]);
    $sql("UPDATE anaa_entries SET title = 'Renamed later' WHERE id = ?", [$entryId]);
    $check('renaming the catalogue entry later does not rewrite the winner',
        $one('SELECT nominee_title FROM anaa_winners WHERE category_id = ?', [$catA]) === $wa['nominee_title']);
    $check('no category has more than one winner',
        (int) $one('SELECT COUNT(*) FROM (SELECT category_id FROM anaa_winners WHERE edition_id = ? GROUP BY category_id HAVING COUNT(*) > 1) x', [$edId]) === 0);
    $check('the edition is now in Winners with a publication time and a recorded transition',
        $one('SELECT phase FROM anaa_editions WHERE id = ?', [$edId]) === 'winners'
        && $one('SELECT winners_published_at FROM anaa_editions WHERE id = ?', [$edId]) !== null
        && (int) $one("SELECT COUNT(*) FROM anaa_phase_transitions WHERE edition_id = ? AND to_phase = 'winners'", [$edId]) === 1);
    $check('publishing does not archive', $one('SELECT archived_at FROM anaa_editions WHERE id = ?', [$edId]) === null);
    $r = $ws->preparePublish($edId, $actor, ['revision' => 2], $after);
    $check('publishing twice is refused', $has($r, 'edition'));
    $view = $ws->winners($edId);
    $keysOf = function (array $data) use (&$keysOf): array {
        $keys = [];
        foreach ($data as $key => $value) {
            $keys[] = (string) $key;
            if (is_array($value)) {
                $keys = array_merge($keys, $keysOf($value));
            }
        }
        return $keys;
    };
    $voteKeys = array_filter($keysOf($view), static fn (string $key): bool => stripos($key, 'vote') !== false);
    $check('the winners view has no vote counts', $view['published'] === true && count($view['winners']) === 2
        && $voteKeys === []);

    // ======================================================================================
    // Scenario 2: bans, flags, acknowledgements, keep and void
    // ======================================================================================
    $sql('UPDATE anaa_editions SET is_active = NULL WHERE id = ?', [$edId]);
    $fx = anaaVotingFixture($pdo, $actor, 2092, 5, 'anaa-fin.invalid', 'zz-fin2');
    $edId = $fx['edition_id'];
    [$slugA, $slugB] = array_keys($fx['categories']);
    $catA = $fx['categories'][$slugA];
    $catB = $fx['categories'][$slugB];
    $nomA = $fx['nominees'][$slugA];
    $nomB = $fx['nominees'][$slugB];
    $voters = $fx['voters'];
    $uid = static fn (int $i): int => (int) $voters[$i]['id'];
    $vi = VoteIntegrityService::make();
    $rev = fn (int $n): int => (int) $one('SELECT id FROM anaa_result_revisions WHERE edition_id = ? AND revision = ?', [$edId, $n]);
    $cat = function (int $n, int $categoryId) use ($pdo, $rev): array {
        $stmt = $pdo->prepare('SELECT * FROM anaa_result_categories WHERE revision_id = ? AND category_id = ?');
        $stmt->execute([$rev($n), $categoryId]);
        return $stmt->fetch();
    };
    $d1 = $at('2092-02-01 10:00:00');
    $v->submit($voters[0], [$slugA => $nomA[0], $slugB => $nomB[0]], $d1);
    $v->submit($voters[1], [$slugA => $nomA[1], $slugB => $nomB[0]], $d1);
    $v->submit($voters[2], [$slugB => $nomB[0]], $d1);
    $v->submit($voters[3], [$slugB => $nomB[1]], $d1);

    $closed = $at('2092-02-06 12:00:00');
    $after = $at('2092-02-10 12:00:00');
    $rs->calculate($edId, $actor, $closed);
    $prepared = $rn->prepareStart($edId, $actor, ['reason' => 'Category A finished tied for first.', 'revision' => 1], $closed);
    $rn->commitStart($prepared['context'], $actor, $closed);
    $runoffA = (int) $one('SELECT id FROM anaa_runoffs WHERE category_id = ?', [$catA]);
    $rn->submit($voters[2], [$slugA => $nomA[0]], $at('2092-02-07 10:00:00'));
    $rn->submit($voters[3], [$slugA => $nomA[0]], $at('2092-02-07 10:00:00'));
    $rn->submit($voters[4], [$slugA => $nomA[1]], $at('2092-02-07 10:00:00'));
    $rs->calculateAfterRunoffs($edId, $actor, $after);
    $check('revision 2: A is won in the runoff by the first nominee, B was won outright',
        $cat(2, $catA)['outcome'] === 'runoff_winner' && (int) $cat(2, $catA)['leader_nominee_id'] === $nomA[0]
        && $cat(2, $catB)['outcome'] === 'winner' && (int) $cat(2, $catA)['needs_review'] === 0);

    // ---- A ban changes the original vote while a closed runoff stands ----------------------------
    $sql('UPDATE users SET banned_at = ? WHERE id = ?', ['2092-01-01 00:00:00', $uid(0)]);
    $r = $vi->invalidateForBannedMember($uid(0), null, $after);
    $check('banning a voter creates revision 3', $r['status'] === 'invalidated' && $r['revision'] === 3);
    $check('category A is flagged and its runoff needs review; category B is untouched',
        (int) $cat(3, $catA)['needs_review'] === 1 && $cat(3, $catA)['review_note'] === 'The runoff needs review.'
        && (int) $cat(3, $catB)['needs_review'] === 0
        && (int) $one('SELECT needs_review FROM anaa_runoffs WHERE id = ?', [$runoffA]) === 1);
    $check('the runoff is still there with its ballot and votes',
        (int) $one('SELECT COUNT(*) FROM anaa_runoff_nominees WHERE runoff_id = ?', [$runoffA]) === 2
        && (int) $one('SELECT COUNT(*) FROM anaa_runoff_votes WHERE runoff_id = ?', [$runoffA]) === 3);

    $sql('UPDATE anaa_result_categories SET needs_review = 1, review_note = ? WHERE revision_id = ? AND category_id = ?', ['Test flag.', $rev(3), $catB]);

    $r = $ws->prepareConfirmResults($edId, $actor, ['revision' => 3, 'acknowledge' => []], $after);
    $check('confirming without acknowledging the flagged categories is refused', $has($r, 'acknowledge'));
    $r = $ws->prepareConfirmResults($edId, $actor, ['revision' => 3, 'acknowledge' => [$slugA, $slugB]], $after);
    $check('acknowledging is not enough for a runoff that needs review: it must be kept or voided',
        !$has($r, 'acknowledge') && $has($r, $slugA) && str_contains($r['errors'][$slugA], 'Keep or void') && !$has($r, $slugB));
    $r = $rn->prepareReview($edId, $member, ['category' => $slugA, 'decision' => 'keep', 'reason' => 'The runoff result stands.', 'revision' => 3], $after);
    $check('a member cannot record a review decision', $has($r, 'permission'));
    $r = $rn->prepareReview($edId, $actor, ['category' => $slugB, 'decision' => 'keep', 'reason' => 'There is no runoff here.', 'revision' => 3], $after);
    $check('a category without a runoff cannot be reviewed', $has($r, 'edition'));
    $r = $rn->prepareReview($edId, $actor, ['category' => $slugA, 'decision' => 'keep', 'reason' => 'short', 'revision' => 3], $after);
    $check('a review decision needs a reason of at least 10 characters', $has($r, 'reason'));
    $prepared = $rn->prepareReview($edId, $actor, ['category' => $slugA, 'decision' => 'keep', 'reason' => 'The runoff result still stands after the ban.', 'revision' => 3], $after);
    $rn->commitReview($prepared['context'], $actor, $after);
    $row = $pdo->query("SELECT * FROM anaa_runoffs WHERE id = {$runoffA}")->fetch();
    $check('keeping the runoff is recorded against revision 3 and clears the flag',
        $row['review_decision'] === 'kept' && (int) $row['needs_review'] === 0 && (int) $row['review_revision_id'] === $rev(3)
        && str_contains((string) $row['review_reason'], 'still stands'));
    $r = $ws->prepareConfirmResults($edId, $actor, ['revision' => 3, 'acknowledge' => [$slugA, $slugB]], $after);
    $check('with both flags acknowledged and the runoff kept, revision 3 could be confirmed', isset($r['context']));

    // ---- A second ban makes the decision stale; a flag survives the recalculation -----------------
    $sql('UPDATE users SET banned_at = ? WHERE id = ?', ['2092-01-02 00:00:00', $uid(4)]);
    $r = $vi->invalidateForBannedMember($uid(4), null, $after);
    $check('banning a runoff voter creates revision 4', $r['status'] === 'invalidated' && $r['votes'] === 0 && $r['runoff_votes'] === 1 && $r['revision'] === 4);
    $check('an unacknowledged flag survives the recalculation (carried forward from the unconfirmed revision)',
        (int) $cat(4, $catB)['needs_review'] === 1 && $cat(4, $catB)['review_note'] === 'Test flag.');
    $check('the runoff needs review again', (int) $one('SELECT needs_review FROM anaa_runoffs WHERE id = ?', [$runoffA]) === 1);
    $r = $ws->prepareConfirmResults($edId, $actor, ['revision' => 4, 'acknowledge' => [$slugA, $slugB]], $after);
    $check('the earlier keep decision is stale: it was made against revision 3, so a new decision is required',
        $has($r, $slugA) && str_contains($r['errors'][$slugA], 'Keep or void'));
    $r = $ws->prepareConfirmResults($edId, $actor, ['revision' => 3, 'acknowledge' => [$slugA, $slugB]], $after);
    $check('revision 3 can no longer be confirmed because a newer revision exists', $has($r, 'edition'));

    // ---- Voiding: only because the revised original results show a single leader ------------------
    $prepared = $rn->prepareReview($edId, $actor, ['category' => $slugA, 'decision' => 'void', 'reason' => 'The banned votes decided the original tie, so the runoff is moot.', 'revision' => 4], $after);
    $check('voiding is allowed: the revised original results show a single leader', isset($prepared['context']));
    $out = $rn->commitReview($prepared['context'], $actor, $after);
    $row = $pdo->query("SELECT * FROM anaa_runoffs WHERE id = {$runoffA}")->fetch();
    $check('the runoff is voided against the new revision 5, not deleted',
        $out['metadata']['revision'] === 5 && $row['review_decision'] === 'voided' && (int) $row['needs_review'] === 0
        && (int) $row['review_revision_id'] === $rev(5));
    $check('every runoff vote and the ballot are preserved as evidence',
        (int) $one('SELECT COUNT(*) FROM anaa_runoff_votes WHERE runoff_id = ?', [$runoffA]) === 2
        && (int) $one('SELECT COUNT(*) FROM anaa_runoff_nominees WHERE runoff_id = ?', [$runoffA]) === 2
        && (int) $one("SELECT COUNT(*) FROM anaa_results WHERE revision_id = ? AND stage = 'runoff'", [$rev(5)]) === 2);
    $check('revision 5 decides A from the original votes (the second nominee), flagged because the winner changed',
        $cat(5, $catA)['outcome'] === 'winner' && (int) $cat(5, $catA)['leader_nominee_id'] === $nomA[1] && (int) $cat(5, $catA)['needs_review'] === 1);
    $check('revision 4 is unchanged: it still shows the runoff winner',
        $cat(4, $catA)['outcome'] === 'runoff_winner' && (int) $cat(4, $catA)['leader_nominee_id'] === $nomA[0]);
    $r = $rn->prepareReview($edId, $actor, ['category' => $slugA, 'decision' => 'keep', 'reason' => 'Changing my mind about this.', 'revision' => 5], $after);
    $check('a voided runoff cannot be reviewed again', $has($r, 'edition') && str_contains($r['errors']['edition'], 'already voided'));
    $r = $rn->submit($voters[2], [$slugA => $nomA[0]], $at('2092-02-08 10:00:00'));
    $check('a voided runoff takes no more votes', $r['success'] === false && $r['results'][$slugA]['status'] === 'invalid');

    // ---- Confirming and the safeguards around it --------------------------------------------------
    $r = $ws->prepareConfirmResults($edId, $actor, ['revision' => 5, 'acknowledge' => [$slugA]], $after);
    $check('the carried-forward flag on B must also be acknowledged', $has($r, 'acknowledge') && !$has($r, $slugA) && !$has($r, $slugB));
    $prepared = $ws->prepareConfirmResults($edId, $actor, ['revision' => 5, 'acknowledge' => [$slugB, $slugA, $slugA]], $after);
    $check('acknowledging every flagged category (in any order) is accepted', isset($prepared['context']));
    $out = $ws->commitConfirmResults($prepared['context'], $actor, $after);
    $check('revision 5 is confirmed, revisions 3 and 4 are not, with two flags acknowledged',
        $out['metadata']['acknowledged'] === 2 && $one('SELECT confirmed_at FROM anaa_result_revisions WHERE id = ?', [$rev(5)]) !== null
        && $one('SELECT confirmed_at FROM anaa_result_revisions WHERE id = ?', [$rev(3)]) === null
        && $one('SELECT confirmed_at FROM anaa_result_revisions WHERE id = ?', [$rev(4)]) === null);
    $r = $ws->readiness($edId, $after);
    $check('readiness now allows publishing', $r['can_publish'] === true && $r['confirmed'] === true);

    $sql('UPDATE users SET banned_at = ? WHERE id = ?', ['2092-01-03 00:00:00', $uid(1)]);
    $r = $vi->invalidateForBannedMember($uid(1), null, $after);
    $check('a ban after confirmation but before publishing creates a new, unconfirmed revision 6', $r['status'] === 'invalidated' && $r['revision'] === 6
        && $one('SELECT confirmed_at FROM anaa_result_revisions WHERE id = ?', [$rev(6)]) === null
        && $one('SELECT confirmed_at FROM anaa_result_revisions WHERE id = ?', [$rev(5)]) !== null);
    $r = $ws->preparePublish($edId, $actor, ['revision' => 5], $after);
    $check('so the confirmed revision 5 can no longer be published', $has($r, 'edition'));
    $r = $ws->preparePublish($edId, $actor, ['revision' => 6], $after);
    $check('and revision 6 cannot be published until it is confirmed', $has($r, 'edition') && str_contains($r['errors']['edition'], 'Confirm'));
    $r = $ws->readiness($edId, $after);
    $byCategory = array_column($r['categories'], null, 'slug');
    $check('readiness explains it: A is tied again after the voided runoff and needs the fallback; B needs a runoff',
        $r['can_publish'] === false && str_contains((string) $byCategory[$slugA]['blocker'], 'fallback')
        && str_contains((string) $byCategory[$slugB]['blocker'], 'Start a runoff'));
    $r = $ws->recordFallback($edId, $actor, ['category' => $slugA, 'nominee' => $nomA[0], 'reason' => 'Tied again after the voided runoff.', 'revision' => 6], $after);
    $check('a category tied again after a voided runoff can use the fallback', $r['success'] === true);
    $r = $ws->winners($edId);
    $check('nothing was published in this scenario', $r['published'] === false && $r['winners'] === []);
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

$left = (int) $pdo->query('SELECT COUNT(*) FROM anaa_editions WHERE award_year IN (2092, 2093)')->fetchColumn()
    + (int) $pdo->query("SELECT COUNT(*) FROM users WHERE email LIKE '%@anaa-fin.invalid'")->fetchColumn();
$check('everything was rolled back', $left === 0);

echo PHP_EOL . "Passed: {$pass}, Failed: {$fail}" . PHP_EOL;
exit($fail === 0 ? 0 : 1);