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
use App\Services\Awards\AccountRetention;
use App\Services\Awards\DailyWindow;
use App\Services\Awards\VotingService;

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
$at = static fn (string $time): DateTimeImmutable => DailyWindow::parse($time);
$sorted = static function (array $ids): array {
    sort($ids);
    return $ids;
};

$pdo->beginTransaction();

try {
    $sql('UPDATE anaa_editions SET is_active = NULL WHERE is_active = 1');
    $fx = anaaVotingFixture($pdo, $actor, 2094, 5, 'anaa-ret.invalid', 'zz-ret');
    $edId = $fx['edition_id'];
    [$slugA, $slugB] = array_keys($fx['categories']);
    $catA = $fx['categories'][$slugA];
    $nomA = $fx['nominees'][$slugA];
    $voters = $fx['voters'];
    $ids = array_map(static fn (array $u): int => (int) $u['id'], $voters);

    // The fixture gives voters 0, 1 and 2 nominations. Voter 3 gets an original vote, voter 4 a runoff vote.
    VotingService::make()->submit($voters[3], [$slugA => $nomA[0]], $at('2094-02-01 10:00:00'));
    $sql("INSERT INTO anaa_result_revisions (edition_id, revision, reason) VALUES (?, 1, 'initial')", [$edId]);
    $revId = (int) $pdo->lastInsertId();
    $sql("INSERT INTO anaa_runoffs (edition_id, category_id, first_day, last_day, opens_at, closes_at, voter_scope, trigger_revision_id, start_reason)
        VALUES (?, ?, '2094-02-07', '2094-02-09', '2094-02-07 06:00:00', '2094-02-10 00:00:00', 'all_members', ?, 'Tie for first place.')", [$edId, $catA, $revId]);
    $runoffId = (int) $pdo->lastInsertId();
    $sql('INSERT INTO anaa_runoff_nominees (runoff_id, category_id, official_nominee_id, original_votes) VALUES (?, ?, ?, 1), (?, ?, ?, 1)',
        [$runoffId, $catA, $nomA[0], $runoffId, $catA, $nomA[1]]);
    $sql('INSERT INTO anaa_runoff_votes (edition_id, runoff_id, official_nominee_id, user_id, vote_day) VALUES (?, ?, ?, ?, ?)',
        [$edId, $runoffId, $nomA[0], $ids[4], '2094-02-07']);

    $sql('INSERT INTO users (fullname, email, email_verified_at) VALUES (?, ?, ?)',
        ['Bystander', 'bystander-' . bin2hex(random_bytes(3)) . '@anaa-ret.invalid', '2026-01-01 00:00:00']);
    $bystander = (int) $pdo->lastInsertId();

    $check('an empty list is fine', AccountRetention::protectedAmong([]) === []);
    $voted = [$ids[3], $ids[4]];
    $check('accounts that voted or cast a runoff vote are protected while the edition is running',
        $sorted(AccountRetention::protectedAmong($ids)) === $sorted($voted));
    $check('accounts that only nominated are not protected',
        AccountRetention::protectedAmong([$ids[0], $ids[1], $ids[2]]) === []);
    $check('an account that never took part is not protected', AccountRetention::protectedAmong([$bystander]) === []);
    $check('only the voters are returned from a mixed list',
        $sorted(AccountRetention::protectedAmong([...$ids, $bystander])) === $sorted($voted));
    $check('isProtected() agrees',
        AccountRetention::isProtected($ids[3]) && !AccountRetention::isProtected($ids[0]) && !AccountRetention::isProtected($bystander));
    $check('an explicit connection can be passed in',
        AccountRetention::isProtected($ids[3], $pdo) && !AccountRetention::isProtected($bystander, $pdo));
    $check('invalid ids are ignored', AccountRetention::protectedAmong([0, -5, 'x']) === []);

    $many = range(900000001, 901200000, 1000);
    $check('a long list is processed in chunks and still finds exactly the participants',
        $sorted(AccountRetention::protectedAmong([...$many, $ids[3], $ids[4]])) === $sorted([$ids[3], $ids[4]]));

    $sql("UPDATE anaa_editions SET phase = 'nominations' WHERE id = ?", [$edId]);
    $check('protection also holds while the edition is in the nominations phase', AccountRetention::isProtected($ids[3]));

    $sql("UPDATE anaa_editions SET phase = 'winners' WHERE id = ?", [$edId]);
    $check('once winners are published, nobody is protected any more', AccountRetention::protectedAmong($ids) === []);
    $sql("UPDATE anaa_editions SET phase = 'archived' WHERE id = ?", [$edId]);
    $check('and the same for an archived edition', AccountRetention::protectedAmong($ids) === []);
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

$left = (int) $pdo->query('SELECT COUNT(*) FROM anaa_editions WHERE award_year = 2094')->fetchColumn()
    + (int) $pdo->query("SELECT COUNT(*) FROM users WHERE email LIKE '%@anaa-ret.invalid'")->fetchColumn();
$check('everything was rolled back', $left === 0);

echo PHP_EOL . "Passed: {$pass}, Failed: {$fail}" . PHP_EOL;
exit($fail === 0 ? 0 : 1);