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

use App\Database\AnaaTriggers;
use App\Database\Database;
use App\Services\Awards\DailyWindow;
use App\Services\Awards\ResultsService;
use App\Services\Awards\RunoffService;
use App\Services\Awards\VotingService;

$pass = 0;
$fail = 0;

$check = function (string $name, bool $ok) use (&$pass, &$fail): void {
    $ok ? $pass++ : $fail++;
    fwrite($ok ? STDOUT : STDERR, ($ok ? '  PASS  ' : '  FAIL  ') . $name . PHP_EOL);
};

$pdo = Database::connection();
$status = AnaaTriggers::status($pdo);

if ($status['state'] !== 'protected') {
    echo '  SKIPPED  the protection triggers are not installed (' . count($status['missing']) . " of {$status['expected']} missing), so there is nothing to test." . PHP_EOL;
    echo '           Install them with: php bin/anaa-deploy-check.php --install' . PHP_EOL;
    exit(0);
}

$check("all {$status['expected']} protection triggers are installed", true);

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
// True only when the trigger refused the statement (SQLSTATE 45000, error 1644, an ANAA message).
$blocked = function (string $statement, array $params = []) use ($pdo): bool {
    try {
        $pdo->prepare($statement)->execute($params);
    } catch (PDOException $e) {
        return (int) ($e->errorInfo[1] ?? 0) === 1644 && str_contains((string) ($e->errorInfo[2] ?? ''), 'ANAA');
    }

    return false;
};
$allowed = function (string $statement, array $params = []) use ($pdo): bool {
    try {
        $pdo->prepare($statement)->execute($params);
        return true;
    } catch (PDOException) {
        return false;
    }
};
$at = static fn (string $time): DateTimeImmutable => DailyWindow::parse($time);

$pdo->beginTransaction();

try {
    $sql('UPDATE anaa_editions SET is_active = NULL WHERE is_active = 1');
    $fx = anaaVotingFixture($pdo, $actor, 2092, 5, 'anaa-trg.invalid', 'zz-trg');
    $ed = $fx['edition_id'];
    [$a, $b] = array_keys($fx['categories']);
    $catA = $fx['categories'][$a];
    $nomA = $fx['nominees'][$a];
    $nomB = $fx['nominees'][$b];
    $voters = $fx['voters'];
    $voterId = static fn (int $i): int => (int) $voters[$i]['id'];
    $v = VotingService::make();
    $rs = ResultsService::make();
    $rn = RunoffService::make();

    // Both categories tied, results calculated, runoffs started and one runoff vote cast: every table has rows.
    $v->submit($voters[0], [$a => $nomA[0], $b => $nomB[0]], $at('2092-02-01 10:00:00'));
    $v->submit($voters[1], [$a => $nomA[1], $b => $nomB[1]], $at('2092-02-01 10:00:00'));
    $closed = $at('2092-02-06 12:00:00');
    $rs->calculate($ed, $actor, $closed);
    $prepared = $rn->prepareStart($ed, $actor, ['reason' => 'Both categories finished tied for first.', 'revision' => 1], $closed);
    $rn->commitStart($prepared['context'], $actor, $closed);
    $rn->submit($voters[2], [$a => $nomA[0]], $at('2092-02-07 10:00:00'));
    $rev = (int) $one('SELECT id FROM anaa_result_revisions WHERE edition_id = ? AND revision = 1', [$ed]);
    $runoffA = (int) $one('SELECT id FROM anaa_runoffs WHERE edition_id = ? AND category_id = ?', [$ed, $catA]);

    $sql('INSERT INTO anaa_winner_resolutions (edition_id, category_id, revision_id, selected_nominee_id, reason) VALUES (?, ?, ?, ?, ?)',
        [$ed, $catA, $rev, $nomA[0], 'Trigger test resolution.']);
    $sql('INSERT INTO anaa_vote_invalidations (edition_id, user_id, ban_marker) VALUES (?, ?, ?)', [$ed, $voterId(4), '2092-01-01 00:00:00']);
    $sql('INSERT INTO anaa_edition_snapshots (edition_id, kind, payload, checksum) VALUES (?, ?, ?, ?)', [$ed, 'public_winners', '{}', hash('sha256', '{}')]);
    $sql('INSERT INTO anaa_protection_events (event, detail) VALUES (?, ?)', ['triggers_installed', 'trigger test (rolled back)']);

    $check('the fixture has rows to protect: nominees, nomination snapshots, votes and runoffs',
        (int) $one('SELECT COUNT(*) FROM anaa_official_nominees WHERE edition_id = ?', [$ed]) > 0
        && (int) $one('SELECT COUNT(*) FROM anaa_nomination_snapshots WHERE edition_id = ?', [$ed]) > 0
        && (int) $one('SELECT COUNT(*) FROM anaa_votes WHERE edition_id = ?', [$ed]) > 0
        && (int) $one('SELECT COUNT(*) FROM anaa_runoff_votes WHERE edition_id = ?', [$ed]) > 0);

    $winnerInsert = 'INSERT INTO anaa_winners (edition_id, category_id, official_nominee_id, nominee_title, category_name,
        category_slug, category_accent, award_year, resolution_method, revision_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
    $winnerParams = [$ed, $catA, $nomA[0], 'Test nominee', 'TEST', $a, 'gold', 2092, 'votes', $rev];

    // ---- While the edition is running ---------------------------------------------------------------
    $check('a winner can be written while the edition is in Voting', $allowed($winnerInsert, $winnerParams));
    $check('a revision accepts nothing but its confirmation stamp',
        $blocked("UPDATE anaa_result_revisions SET reason = 'x' WHERE id = ?", [$rev]));
    $check('the confirmation stamp itself is accepted',
        $allowed("UPDATE anaa_result_revisions SET confirmed_at = '2092-02-06 12:00:00', confirmed_by = ? WHERE id = ?", [(int) $actor['id'], $rev]));
    $check('a confirmed revision cannot be stamped again',
        $blocked("UPDATE anaa_result_revisions SET confirmed_at = '2092-02-07 12:00:00' WHERE id = ?", [$rev]));
    $check('an edition snapshot is never changed or deleted, even while the edition is running',
        $blocked("UPDATE anaa_edition_snapshots SET payload = '[]' WHERE edition_id = ?", [$ed])
        && $blocked('DELETE FROM anaa_edition_snapshots WHERE edition_id = ?', [$ed]));
    $check('protection events are append-only',
        $blocked("UPDATE anaa_protection_events SET detail = 'x' WHERE detail = ?", ['trigger test (rolled back)'])
        && $blocked('DELETE FROM anaa_protection_events WHERE detail = ?', ['trigger test (rolled back)']));

    // ---- Once the edition has winners ------------------------------------------------------------------
    $sql("UPDATE anaa_editions SET phase = 'winners' WHERE id = ?", [$ed]);
    $official = $pdo->query("SELECT entry_id, snapshot_id FROM anaa_official_nominees WHERE id = {$nomA[0]}")->fetch();
    $candidate = (int) $one('SELECT potential_nominee_id FROM anaa_nomination_snapshots WHERE edition_id = ? AND category_id = ? LIMIT 1', [$ed, $catA]);

    $cases = [
        'anaa_votes' => ['edition_id', $ed, 'INSERT INTO anaa_votes (edition_id, category_id, official_nominee_id, user_id, vote_day) VALUES (?, ?, ?, ?, ?)',
            [$ed, $catA, $nomA[0], $voterId(4), '2092-02-03']],
        'anaa_runoff_votes' => ['edition_id', $ed, 'INSERT INTO anaa_runoff_votes (edition_id, runoff_id, official_nominee_id, user_id, vote_day) VALUES (?, ?, ?, ?, ?)',
            [$ed, $runoffA, $nomA[1], $voterId(4), '2092-02-08']],
        'anaa_runoffs' => ['edition_id', $ed, 'INSERT INTO anaa_runoffs (edition_id, category_id, first_day, last_day, opens_at, closes_at, voter_scope, trigger_revision_id, start_reason)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)', [$ed, $catA, '2092-02-07', '2092-02-09', '2092-02-07 06:00:00', '2092-02-10 00:00:00', 'all_members', $rev, 'Trigger test.']],
        'anaa_runoff_nominees' => ['runoff_id', $runoffA, 'INSERT INTO anaa_runoff_nominees (runoff_id, category_id, official_nominee_id, original_votes) VALUES (?, ?, ?, ?)',
            [$runoffA, $catA, $nomA[0], 1]],
        'anaa_result_revisions' => ['edition_id', $ed, 'INSERT INTO anaa_result_revisions (edition_id, revision, reason) VALUES (?, ?, ?)', [$ed, 99, 'initial']],
        'anaa_result_categories' => ['revision_id', $rev, 'INSERT INTO anaa_result_categories (revision_id, category_id, total_votes, distinct_voters, outcome) VALUES (?, ?, ?, ?, ?)',
            [$rev, $catA, 0, 0, 'tie']],
        'anaa_results' => ['revision_id', $rev, 'INSERT INTO anaa_results (revision_id, category_id, stage, official_nominee_id, votes, distinct_voters, rank_position, percent)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)', [$rev, $catA, 'original', $nomA[0], 0, 0, 1, '0.00']],
        'anaa_winner_resolutions' => ['edition_id', $ed, 'INSERT INTO anaa_winner_resolutions (edition_id, category_id, revision_id, selected_nominee_id, reason) VALUES (?, ?, ?, ?, ?)',
            [$ed, $catA, $rev, $nomA[1], 'Trigger test.']],
        'anaa_winners' => ['edition_id', $ed, $winnerInsert, $winnerParams],
        'anaa_vote_invalidations' => ['edition_id', $ed, 'INSERT INTO anaa_vote_invalidations (edition_id, user_id, ban_marker) VALUES (?, ?, ?)',
            [$ed, $voterId(3), '2092-01-02 00:00:00']],
        'anaa_official_nominees' => ['edition_id', $ed, 'INSERT INTO anaa_official_nominees (edition_id, category_id, entry_id, snapshot_id, position, title, nomination_count, distinct_members, rank_position)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)', [$ed, $catA, (int) $official['entry_id'], (int) $official['snapshot_id'], 9, 'Trigger test', 0, 0, 9]],
        'anaa_nomination_snapshots' => ['edition_id', $ed, 'INSERT INTO anaa_nomination_snapshots (edition_id, category_id, potential_nominee_id, nomination_count, distinct_members, rank_position, official_limit)
            VALUES (?, ?, ?, ?, ?, ?, ?)', [$ed, $catA, $candidate, 0, 0, 1, 2]],
    ];

    foreach ($cases as $table => [$column, $value, $insert, $params]) {
        $check("{$table}: insert, update and delete are refused once the edition has winners",
            $blocked($insert, $params)
            && $blocked("UPDATE {$table} SET {$column} = {$column} WHERE {$column} = ?", [$value])
            && $blocked("DELETE FROM {$table} WHERE {$column} = ?", [$value]));
    }

    $check('an account purge still works once the edition has winners: the votes stay, with user_id cleared (a foreign-key SET NULL does not fire the triggers)',
        $allowed('DELETE FROM users WHERE id = ?', [$voterId(1)])
        && (int) $one('SELECT COUNT(*) FROM anaa_votes WHERE edition_id = ? AND user_id IS NULL', [$ed]) > 0);
    $check('a snapshot can still be added once the edition has winners (the archive does this)',
        $allowed('INSERT INTO anaa_edition_snapshots (edition_id, kind, payload, checksum) VALUES (?, ?, ?, ?)', [$ed, 'archive_test', '{}', hash('sha256', '{}')]));
    $check('and still never changed or deleted',
        $blocked("UPDATE anaa_edition_snapshots SET payload = '[]' WHERE edition_id = ?", [$ed])
        && $blocked('DELETE FROM anaa_edition_snapshots WHERE edition_id = ?', [$ed]));

    // ---- The edition itself ------------------------------------------------------------------------------
    $check('an edition cannot move back from winners',
        $blocked("UPDATE anaa_editions SET phase = 'voting' WHERE id = ?", [$ed])
        && $blocked("UPDATE anaa_editions SET phase = 'nominations' WHERE id = ?", [$ed])
        && $blocked("UPDATE anaa_editions SET phase = 'coming_soon' WHERE id = ?", [$ed]));
    $check('other changes to the edition are not affected', $allowed('UPDATE anaa_editions SET is_active = NULL WHERE id = ?', [$ed]));
    $check('it can still move forward, to archived', $allowed("UPDATE anaa_editions SET phase = 'archived' WHERE id = ?", [$ed]));
    $check('and cannot move back from archived', $blocked("UPDATE anaa_editions SET phase = 'winners' WHERE id = ?", [$ed]));
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

$left = (int) $pdo->query('SELECT COUNT(*) FROM anaa_editions WHERE award_year = 2092')->fetchColumn()
    + (int) $pdo->query("SELECT COUNT(*) FROM users WHERE email LIKE '%@anaa-trg.invalid'")->fetchColumn()
    + (int) $pdo->query("SELECT COUNT(*) FROM anaa_protection_events WHERE detail = 'trigger test (rolled back)'")->fetchColumn();
$check('everything was rolled back', $left === 0);

echo PHP_EOL . "Passed: {$pass}, Failed: {$fail}" . PHP_EOL;
exit($fail === 0 ? 0 : 1);