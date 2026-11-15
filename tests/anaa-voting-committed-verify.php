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
use App\Models\LoginSession;
use App\Services\Awards\DailyWindow;
use App\Services\Awards\VotingService;
use App\Services\ProtectedChangeService;
use App\Services\StepUpService;

// ---- Worker mode: one vote request in its own process ----------------------------------------
if (($argv[1] ?? '') === 'worker') {
    try {
        $startAt = (float) $argv[2];
        $userId = (int) $argv[3];
        $votes = json_decode((string) base64_decode($argv[4]), true);
        $clock = DailyWindow::parse((string) base64_decode($argv[5]));
        $user = Database::connection()->query('SELECT * FROM users WHERE id = ' . $userId)->fetch();

        while (microtime(true) < $startAt) {
            usleep(200); // everyone starts at the same instant
        }

        echo json_encode(VotingService::make()->submit($user, $votes, $clock));
        exit(0);
    } catch (Throwable $e) {
        echo json_encode(['fatal' => $e->getMessage()]);
        exit(3);
    }
}

require_once __DIR__ . '/anaa-fixture.php';

$pass = 0;
$fail = 0;

$check = function (string $name, bool $ok) use (&$pass, &$fail): void {
    $ok ? $pass++ : $fail++;
    fwrite($ok ? STDOUT : STDERR, ($ok ? '  PASS  ' : '  FAIL  ') . $name . PHP_EOL);
};

$pdo = Database::connection();
$one = function (string $statement, array $params = []) use ($pdo): mixed {
    $stmt = $pdo->prepare($statement);
    $stmt->execute($params);
    return $stmt->fetchColumn();
};

if ((int) $pdo->query('SELECT COUNT(*) FROM anaa_editions WHERE is_active = 1')->fetchColumn() > 0
    || (int) $pdo->query('SELECT COUNT(*) FROM anaa_editions WHERE award_year = 2096')->fetchColumn() > 0
) {
    fwrite(STDERR, "Refusing to run: an edition is active (or 2096 exists). This script writes real rows and needs a database\n"
        . "with no active edition. Run it before creating the real edition, or against a copy.\n");
    exit(2);
}

$domain = 'anaa-race.invalid';
anaaCleanupFixture($pdo, 2096, $domain);

/** Runs the jobs as parallel PHP processes released at the same moment. @return list<array<string, mixed>> */
$parallel = function (array $jobs) use ($pdo): array {
    $startAt = microtime(true) + 2.5;
    $procs = [];

    foreach ($jobs as $i => $job) {
        $cmd = [PHP_BINARY, __FILE__, 'worker', (string) $startAt, (string) $job['user'],
            base64_encode(json_encode($job['votes'])), base64_encode($job['clock'])];
        $procs[$i] = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $procs[$i] = ['proc' => $procs[$i], 'pipes' => $pipes];
    }

    $out = [];

    foreach ($procs as $i => $p) {
        $stdout = stream_get_contents($p['pipes'][1]);
        $stderr = stream_get_contents($p['pipes'][2]);
        fclose($p['pipes'][1]);
        fclose($p['pipes'][2]);
        $code = proc_close($p['proc']);
        $decoded = json_decode((string) $stdout, true);
        $out[$i] = ['exit' => $code, 'result' => is_array($decoded) ? $decoded : null, 'raw' => $stdout, 'err' => $stderr];
    }

    return $out;
};

try {
    $password = 'Test-pass-1!';
    $pdo->prepare('INSERT INTO users (fullname, email, password, role, email_verified_at) VALUES (?, ?, ?, ?, NULL)')
        ->execute(['RaceStaff', 'racestaff@' . $domain, password_hash($password, PASSWORD_DEFAULT), 'moderator']);
    $staff = $pdo->query('SELECT * FROM users WHERE id = ' . (int) $pdo->lastInsertId())->fetch();
    $pdo->prepare('INSERT INTO users (fullname, email, password, role, email_verified_at) VALUES (?, ?, ?, ?, NULL)')
        ->execute(['RaceMember', 'racemember@' . $domain, password_hash($password, PASSWORD_DEFAULT), 'member']);
    $member = $pdo->query('SELECT * FROM users WHERE id = ' . (int) $pdo->lastInsertId())->fetch();

    $sessionId = (new LoginSession($pdo))->create([
        'user_id' => (int) $staff['id'], 'session_id_hash' => hash('sha256', 'anaa-race-' . bin2hex(random_bytes(8))),
        'device_identifier_hash' => hash('sha256', 'anaa-race-device'), 'auth_session_version' => (int) ($staff['auth_session_version'] ?? 1),
        'device_type' => null, 'brand' => null, 'model' => null, 'os' => null, 'os_version' => null, 'browser' => null,
        'browser_version' => null, 'is_bot' => false, 'ip_address' => '127.0.0.1', 'location_city' => null,
        'location_region' => null, 'location_country' => null, 'location_country_code' => null, 'user_agent' => 'anaa-voting-committed-verify',
    ]);

    if ($sessionId === false) {
        throw new RuntimeException('Could not create a login session for the test staff account.');
    }

    $sessionId = (int) $sessionId;
    $fx = anaaVotingFixture($pdo, $staff, 2096, 8, $domain, 'zz-race');
    $edId = $fx['edition_id'];
    [$slugA, $slugB] = array_keys($fx['categories']);
    $catA = $fx['categories'][$slugA];
    $catB = $fx['categories'][$slugB];
    $nomA = $fx['nominees'][$slugA];
    $nomB = $fx['nominees'][$slugB];
    $voters = $fx['voters'];
    $uid = static fn (int $i): int => (int) $voters[$i]['id'];
    $rows = fn (int $userId, int $categoryId): int => (int) $one('SELECT COUNT(*) FROM anaa_votes WHERE user_id = ? AND category_id = ?', [$userId, $categoryId]);
    $day1 = '2096-02-01 10:00:00';
    $clean = fn (array $outcomes): bool => array_reduce($outcomes, static fn (bool $ok, array $o): bool
        => $ok && $o['exit'] === 0 && $o['result'] !== null && !isset($o['result']['fatal']), true);

    $check('the committed fixture reaches the Voting phase', $one('SELECT phase FROM anaa_editions WHERE id = ?', [$edId]) === 'voting');

    // ---- Race 1: one member, one category, one day, ten parallel requests, two different nominees ----
    $jobs = [];

    for ($i = 0; $i < 10; $i++) {
        $jobs[] = ['user' => $uid(0), 'votes' => [$slugA => $nomA[$i % 2]], 'clock' => $day1];
    }

    $out = $parallel($jobs);
    $accepted = 0;

    foreach ($out as $o) {
        $status = $o['result']['results'][$slugA]['status'] ?? null;
        $status === 'accepted' && $accepted++;
    }

    $check('race 1: every worker finished cleanly', $clean($out));
    $check('race 1: exactly one request won, the rest were duplicate or locked', $accepted === 1);
    $check('race 1: exactly one row exists', $rows($uid(0), $catA) === 1);

    // ---- Race 2: six members, two parallel requests each -------------------------------------------
    $jobs = [];

    for ($member_i = 1; $member_i <= 6; $member_i++) {
        for ($copy = 0; $copy < 2; $copy++) {
            $jobs[] = ['user' => $uid($member_i), 'votes' => [$slugA => $nomA[0]], 'clock' => $day1];
        }
    }

    $out = $parallel($jobs);
    $accepted = 0;

    foreach ($out as $o) {
        ($o['result']['results'][$slugA]['status'] ?? null) === 'accepted' && $accepted++;
    }

    $perMember = true;

    for ($member_i = 1; $member_i <= 6; $member_i++) {
        $perMember = $perMember && $rows($uid($member_i), $catA) === 1;
    }

    $check('race 2: every worker finished cleanly', $clean($out));
    $check('race 2: one winner per member (6 accepted out of 12 requests)', $accepted === 6 && $perMember);

    // ---- Race 3: one member, both categories, opposite order, with different nominees --------------
    $jobs = [];

    for ($i = 0; $i < 4; $i++) {
        $jobs[] = ['user' => $uid(7), 'votes' => [$slugA => $nomA[0], $slugB => $nomB[0]], 'clock' => $day1];
        $jobs[] = ['user' => $uid(7), 'votes' => [$slugB => $nomB[1], $slugA => $nomA[1]], 'clock' => $day1];
    }

    $out = $parallel($jobs);
    $check('race 3: no deadlock or fatal error across 8 parallel mixed-order requests', $clean($out));
    $check('race 3: each category holds exactly one vote for the member, and neither category blocked the other',
        $rows($uid(7), $catA) === 1 && $rows($uid(7), $catB) === 1);

    $total = (int) $one('SELECT COUNT(*) FROM anaa_votes WHERE edition_id = ?', [$edId]);
    $check('the database holds exactly the expected votes (1 + 6 + 2)', $total === 9);

    $v = VotingService::make();
    $next = $v->submit($voters[7], [$slugA => $nomA[0], $slugB => $nomB[0]], DailyWindow::parse('2096-02-02 10:00:00'));
    $check('the next UTC day is a fresh start for the same member', $next['success'] === true && $next['accepted'] === 2);

    // ---- Closing voting early through the real step-up flow ----------------------------------------
    $stepUp = StepUpService::make();
    $protected = ProtectedChangeService::make();
    $scope = 'anaa.voting.close';
    $early = DailyWindow::parse('2096-02-03 10:00:00');
    $reason = 'The community has settled and voting has gone quiet.';
    $run = fn (?string $token, array $input): array => $protected->execute($staff, $sessionId, $scope, $token,
        'anaa.voting.closed_early', 'anaa_edition', (string) $edId,
        static fn () => $v->prepareCloseEarly($edId, $staff, $input, $early),
        static fn ($context) => $v->commitCloseEarly($context, $staff, $early));
    $closedAt = fn (): mixed => $one("SELECT closed_early_at FROM anaa_phase_windows WHERE edition_id = ? AND phase = 'voting'", [$edId]);
    $audits = fn (string $action, string $outcome): int => (int) $one(
        'SELECT COUNT(*) FROM admin_audit_logs WHERE action = ? AND resource_id = ? AND outcome = ?', [$action, (string) $edId, $outcome]);

    $denied = $stepUp->verifyPassword($member, $sessionId, $scope, $password);
    $check('a member cannot obtain a grant for closing voting (403)', $denied['ok'] === false && $denied['status'] === 403);
    $r = $run(null, ['reason' => $reason]);
    $check('without a grant, closing voting is refused and nothing changes',
        $r['success'] === false && $r['status'] === 403 && ($r['code'] ?? '') === 'step_up_required' && $closedAt() === null);

    $grant = $stepUp->verifyPassword($staff, $sessionId, $scope, $password);
    $check('a moderator can pass step-up for closing voting', $grant['ok'] === true);
    $r = $run($grant['token'], ['reason' => 'short']);
    $check('a short reason is refused, audited as a failure, and nothing changes',
        $r['success'] === false && $r['status'] === 422 && isset($r['errors']['reason']) && $closedAt() === null
        && $audits('anaa.voting.closed_early', 'failure') === 1);

    $wrongScope = $stepUp->verifyPassword($staff, $sessionId, 'anaa.nominees.confirm', $password);
    $r = $run($wrongScope['token'], ['reason' => $reason]);
    $check('a grant for another scope cannot close voting', $r['success'] === false && $r['status'] === 403 && $closedAt() === null);

    $r = $run($grant['token'], ['reason' => $reason]);
    $check('the same grant still works after a validation failure, and voting closes',
        $r['success'] === true && $closedAt() === '2096-02-03 10:00:00');
    $check('closing early is audited once as a success, with the reason',
        $audits('anaa.voting.closed_early', 'success') === 1
        && str_contains((string) $one("SELECT metadata FROM admin_audit_logs WHERE action = 'anaa.voting.closed_early' AND resource_id = ? AND outcome = 'success'", [(string) $edId]), 'gone quiet'));
    $check('closing voting calculated nothing and left the phase alone',
        $one('SELECT phase FROM anaa_editions WHERE id = ?', [$edId]) === 'voting'
        && (int) $one('SELECT COUNT(*) FROM anaa_result_revisions WHERE edition_id = ?', [$edId]) === 0
        && (int) $one('SELECT COUNT(*) FROM anaa_winners WHERE edition_id = ?', [$edId]) === 0);
    $r = $run($grant['token'], ['reason' => $reason]);
    $check('the same grant cannot be used twice', $r['success'] === false && $r['status'] === 403);

    $after = $v->submit($voters[5], [$slugB => $nomB[0]], DailyWindow::parse('2096-02-03 11:00:00'));
    $check('votes after the early close are refused (409)', $after['success'] === false && $after['status'] === 409);
} catch (Throwable $e) {
    $fail++;
    fwrite(STDERR, '  FAIL  unexpected error: ' . $e->getMessage() . PHP_EOL . $e->getTraceAsString() . PHP_EOL);
} finally {
    anaaCleanupFixture($pdo, 2096, $domain);
}

$left = (int) $pdo->query('SELECT COUNT(*) FROM anaa_editions WHERE award_year = 2096')->fetchColumn()
    + (int) $pdo->query("SELECT COUNT(*) FROM users WHERE email LIKE '%@{$domain}'")->fetchColumn();
$check('the fixture was cleaned up', $left === 0);

echo PHP_EOL . "Passed: {$pass}, Failed: {$fail}" . PHP_EOL;
echo "(Audit rows from this run stay in admin_audit_logs: the log is append-only by design.)" . PHP_EOL;
exit($fail === 0 ? 0 : 1);