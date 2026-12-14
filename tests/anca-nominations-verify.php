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
use App\Services\Anca\AncaCategoryService;
use App\Services\Anca\AncaEditionService;
use App\Services\Anca\AncaNominationService;
use App\Services\Awards\DailyWindow;

$pass = 0;
$fail = 0;

$check = function (string $name, bool $ok) use (&$pass, &$fail): void {
    $ok ? $pass++ : $fail++;
    fwrite($ok ? STDOUT : STDERR, ($ok ? '  PASS  ' : '  FAIL  ') . $name . PHP_EOL);
};
$failed = static fn (array $r, int $status): bool => $r['success'] === false && $r['status'] === $status;

$pdo = Database::connection();
$admin = $pdo->query("SELECT * FROM users WHERE role = 'admin' AND banned_at IS NULL AND deleted_at IS NULL
    ORDER BY id LIMIT 1")->fetch();

if (!$admin) {
    fwrite(STDERR, "Needs at least one admin account in users.\n");
    exit(1);
}

$tag = bin2hex(random_bytes(3));
$count = static fn (): int => (int) $pdo->query('SELECT COUNT(*) FROM anca_nominations')->fetchColumn();
$before = $count();

$pdo->beginTransaction();

try {
    $make = function (string $suffix, array $over = []) use ($pdo, $tag): array {
        $row = $over + [
            'username' => "zz{$tag}{$suffix}", 'role' => 'member', 'email_verified_at' => '2026-01-01 00:00:00',
            'last_login_at' => '2026-01-02 00:00:00', 'banned_at' => null, 'deleted_at' => null,
            'suspended_until' => null,
        ];
        $pdo->prepare('INSERT INTO users (fullname, email, username, role, email_verified_at, last_login_at,
                banned_at, deleted_at, suspended_until)
            VALUES (:fullname, :email, :username, :role, :email_verified_at, :last_login_at,
                :banned_at, :deleted_at, :suspended_until)')
            ->execute($row + ['fullname' => "ZZ {$tag} {$suffix}", 'email' => "{$tag}{$suffix}@anca.test"]);
        $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ?');
        $stmt->execute([(int) $pdo->lastInsertId()]);

        return $stmt->fetch();
    };

    $voter = $make('v');
    $other = $make('o');
    $good = $make('g');
    $staff = $make('s', ['role' => 'moderator']);
    $expired = $make('x', ['suspended_until' => '2026-01-01 00:00:00']);
    $blocked = [
        'unverified' => $make('u', ['email_verified_at' => null]),
        'never logged in' => $make('n', ['last_login_at' => null]),
        'without a username' => $make('e', ['username' => null]),
        'banned' => $make('b', ['banned_at' => '2026-01-01 00:00:00']),
        'deleted' => $make('d', ['deleted_at' => '2026-01-01 00:00:00']),
        'suspended' => $make('p', ['suspended_until' => '2030-01-01 00:00:00']),
    ];

    $pdo->exec("UPDATE anca_editions SET phase = 'archived', is_active = NULL");
    $base = DailyWindow::now()->setTime(0, 0);
    $d = static fn (int $n): string => $base->modify("+{$n} days")->format('Y-m-d');
    $at = static fn (int $n, string $time): DateTimeImmutable => DailyWindow::parse("{$d($n)} {$time}");
    $now = $at(2, '02:00:00'); // overnight: nominations are continuous

    $editions = AncaEditionService::make();
    $categories = AncaCategoryService::make();
    $service = AncaNominationService::make();

    $editionId = (int) $editions->create(['award_year' => 2091], $admin)['edition']['id'];
    $editions->savePeriod($editionId, 'nominations', ['first_day' => $d(1), 'last_day' => $d(5)], $admin);
    $categories->create($editionId, ['name' => 'General', 'eligibility' => 'all_members'], $admin);
    $categories->create($editionId, ['name' => 'Staff Pick', 'eligibility' => 'staff'], $admin);
    $categories->create($editionId, ['name' => 'Switched Off', 'eligibility' => 'all_members', 'is_active' => false], $admin);

    $check('nothing opens before the controlled start',
        $failed($service->submit($voter, 'general', $good['id'], null, $now), 409));
    $check('the edition starts nominations', $editions->startNominations($editionId, $admin)['success'] === true);
    $check('before the period opens (409)',
        $failed($service->submit($voter, 'general', $good['id'], null, $at(1, '05:00:00')), 409));
    $check('after the period closes (409)',
        $failed($service->submit($voter, 'general', $good['id'], null, $at(6, '00:00:00')), 409));
    $check('search is closed outside the period (409)',
        $failed($service->search($voter, 'general', $tag, $at(6, '00:00:00')), 409));

    // ---- Search and suggestions ----
    $found = $service->search($voter, 'general', $tag, $now);
    $ids = array_column($found['items'] ?? [], 'id');
    sort($ids);
    $expected = [(int) $other['id'], (int) $good['id'], (int) $staff['id'], (int) $expired['id']];
    sort($expected);
    $check('search returns exactly the eligible members, without the searcher', $ids === $expected);
    $check('search exposes only public fields',
        array_keys($found['items'][0] ?? []) === ['id', 'name', 'username', 'avatar', 'color']);
    $check('staff categories return staff only',
        array_column($service->search($voter, 'staff-pick', $tag, $now)['items'], 'id') === [(int) $staff['id']]);
    $check('a one-character search is refused', $failed($service->search($voter, 'general', 'z', $now), 422));
    $check('wildcards are literal', $service->search($voter, 'general', '%%', $now)['items'] === []);
    $check('an inactive category is a 404', $failed($service->search($voter, 'switched-off', $tag, $now), 404));

    $first = array_column($service->suggestions($voter, 'general', $now)['items'], 'id');
    $again = array_column($service->suggestions($voter, 'general', $at(4, '18:00:00'))['items'], 'id');
    $check('suggestions never reroll', $first === $again && count($first) > 0 && count($first) <= 12);
    $check('suggestions exclude the viewer and ineligible accounts', !in_array((int) $voter['id'], $first, true)
        && array_intersect($first, array_map('intval', array_column($blocked, 'id'))) === []);

    // ---- Submission rules ----
    $check('no self-nomination', $failed($service->submit($voter, 'general', $voter['id'], null, $now), 422));

    foreach ($blocked as $label => $target) {
        $check("a member {$label} cannot be nominated",
            $failed($service->submit($voter, 'general', $target['id'], null, $now), 422));
    }

    $check('a non-staff member cannot enter a staff category',
        $failed($service->submit($voter, 'staff-pick', $good['id'], null, $now), 422));
    $check('an unknown category is a 404', $failed($service->submit($voter, 'nope', $good['id'], null, $now), 404));
    $r = $service->submit($voter, 'general', $good['id'], str_repeat('a', 161), $now);
    $check('a long reason is rejected', $failed($r, 422) && isset($r['errors']['reason']));
    $check('a banned member cannot nominate',
        $failed($service->submit($blocked['banned'], 'general', $good['id'], null, $now), 403));

    $r = $service->submit($voter, 'general', $good['id'], 'Always helpful.', $now);
    $check('a nomination is recorded', $r['success'] === true && $r['already_submitted'] === false && $count() === $before + 1);
    $r = $service->submit($voter, 'general', $good['id'], null, $now);
    $check('replaying it records nothing new', $r['success'] === true && $r['already_submitted'] === true
        && $count() === $before + 1);
    $check('it cannot be changed (409)', $failed($service->submit($voter, 'general', $other['id'], null, $now), 409));
    $check('another category is still open', $service->submit($voter, 'staff-pick', $staff['id'], null, $now)['success'] === true);

    $categoryId = (int) $pdo->query("SELECT id FROM anca_categories WHERE edition_id = {$editionId} AND slug = 'general'")->fetchColumn();
    $raw = $pdo->prepare('INSERT INTO anca_nominations (edition_id, category_id, nominator_id, nominee_id) VALUES (?, ?, ?, ?)');

    try {
        $raw->execute([$editionId, $categoryId, $voter['id'], $other['id']]);
        $refused = false;
    } catch (PDOException) {
        $refused = true;
    }
    $check('the database refuses a second nomination', $refused);

    $mine = $service->status($voter, $now);
    $general = $mine['categories'][0] ?? [];
    $check('status shows active categories and my own pick', count($mine['categories']) === 2
        && ($general['nomination']['nominee']['id'] ?? 0) === (int) $good['id']
        && $general['nomination']['reason'] === 'Always helpful.');
    $check('another member sees nothing of it', $service->status($other, $now)['categories'][0]['nomination'] === null);

    $pdo->prepare("UPDATE users SET role = 'member' WHERE id = ?")->execute([$staff['id']]);
    $check('the current role is re-checked',
        $failed($service->submit($other, 'staff-pick', $staff['id'], null, $now), 422));

    $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$good['id']]);
    $row = $pdo->query("SELECT nominee_id FROM anca_nominations WHERE category_id = {$categoryId}")->fetch();
    $check('purging a nominee keeps the row', $row !== false && $row['nominee_id'] === null);
    $check('the purged pick stays locked (409)',
        $failed($service->submit($voter, 'general', $other['id'], null, $now), 409));

    try {
        $raw->execute([$editionId, $categoryId, $other['id'], $other['id']]);
        echo "  NOTE  self-nomination CHECK: not enforced by the database, service only\n";
    } catch (PDOException) {
        echo "  NOTE  self-nomination CHECK: enforced by the database\n";
    }
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

$left = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE email LIKE '{$tag}%@anca.test'")->fetchColumn();
$check('everything was rolled back', $left === 0 && $count() === $before);

echo PHP_EOL . "Passed: {$pass}, Failed: {$fail}" . PHP_EOL;
exit($fail === 0 ? 0 : 1);