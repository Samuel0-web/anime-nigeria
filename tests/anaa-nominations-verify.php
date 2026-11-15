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
use App\Services\Awards\CatalogueService;
use App\Services\Awards\CategoryService;
use App\Services\Awards\DailyWindow;
use App\Services\Awards\EditionService;
use App\Services\Awards\NominationService;
use App\Services\Awards\PhaseService;
use App\Services\Awards\ShortlistService;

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
$audit = fn (string $action, int $id): int => (int) $one('SELECT COUNT(*) FROM admin_audit_logs WHERE action = ? AND resource_id = ?', [$action, (string) $id]);
$at = static fn (string $time): DateTimeImmutable => DailyWindow::parse($time);

$mkUser = function (string $name, array $extra = []) use ($pdo, $sql): array {
    $email = strtolower($name) . '-' . bin2hex(random_bytes(3)) . '@anaa-test.invalid';
    $sql('INSERT INTO users (fullname, email, email_verified_at, banned_at, suspended_until) VALUES (?, ?, ?, ?, ?)',
        [$name, $email, '2026-01-01 00:00:00', $extra['banned_at'] ?? null, $extra['suspended_until'] ?? null]);
    $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ?');
    $stmt->execute([(int) $pdo->lastInsertId()]);
    return $stmt->fetch();
};

$pdo->beginTransaction();

try {
    // One active edition: ours (the real one, if any, is deactivated inside this rolled-back transaction).
    $sql('UPDATE anaa_editions SET is_active = NULL WHERE is_active = 1');
    $e = EditionService::make();
    $c = CategoryService::make();
    $k = CatalogueService::make();
    $s = ShortlistService::make();
    $p = PhaseService::make();
    $n = NominationService::make();

    $u1 = $mkUser('One');
    $u2 = $mkUser('Two');
    $u3 = $mkUser('Three');
    $banned = $mkUser('Banned', ['banned_at' => '2026-01-01 00:00:00']);
    $suspended = $mkUser('Suspended', ['suspended_until' => '2099-01-01 00:00:00']);
    $plain = ['id' => (int) $u1['id'], 'role' => 'member'];

    $edId = (int) $e->create(['award_year' => 2098, 'eligibility_start' => '2025-01-01', 'eligibility_end' => '2025-12-31'], $actor)['edition']['id'];
    $check('the test edition is the active one', $e->get($edId)['is_active'] === true);

    $mk = static fn (array $input): int => (int) ($k->create($input, [], $actor)['entry']['id'] ?? 0);
    $a1 = $mk(['entry_type' => 'anime', 'title' => 'ZZ Nom Anime One', 'release_date' => '2025-05-05']);
    $a2 = $mk(['entry_type' => 'anime', 'title' => 'ZZ Nom Anime Two', 'release_date' => '2025-05-05']);
    $a3 = $mk(['entry_type' => 'anime', 'title' => 'ZZ Nom Anime Three', 'release_date' => '2025-05-05']);
    $a4 = $mk(['entry_type' => 'anime', 'title' => 'ZZ Nom Anime Four', 'release_date' => '2025-05-05']);
    $a5 = $mk(['entry_type' => 'anime', 'title' => 'ZZ Nom Anime Five', 'release_date' => '2025-05-05']);
    $cm = $mk(['entry_type' => 'character', 'title' => 'ZZ Nom Male', 'parent_entry_id' => $a1, 'attributes' => ['gender' => 'male', 'role' => 'lead']]);
    $cm2 = $mk(['entry_type' => 'character', 'title' => 'ZZ Nom Male Two', 'parent_entry_id' => $a2, 'attributes' => ['gender' => 'male', 'role' => 'lead']]);
    $cf = $mk(['entry_type' => 'character', 'title' => 'ZZ Nom Female', 'parent_entry_id' => $a1, 'attributes' => ['gender' => 'female', 'role' => 'lead']]);
    $r = $k->setEligibilityBulk($edId, [$a1, $a2, $a3, $a5, $cm, $cm2, $cf], true, $actor);
    $check('catalogue fixtures are eligible (the fourth anime is deliberately left out)', $r['success'] === true && $r['updated'] === 7);

    $cat1 = (int) $c->create($edId, ['name' => 'ZZ Best Anime', 'slug' => 'zz-best-anime', 'entry_type' => 'anime',
        'shortlist_limit' => 3, 'official_limit' => 2], [], $actor)['category']['id'];
    $cat2 = (int) $c->create($edId, ['name' => 'ZZ Best Male', 'slug' => 'zz-best-male', 'entry_type' => 'character',
        'filter' => ['gender' => 'male'], 'shortlist_limit' => 2, 'official_limit' => 1], [], $actor)['category']['id'];

    // ================= Shortlist =================
    $r = $s->add($cat1, [$a1], $plain);
    $check('a member cannot edit the shortlist (403)', $r['success'] === false && $r['status'] === 403);
    $r = $s->add($cat1, [$a4], $actor);
    $check('an entry that is not eligible is refused', $r['success'] === false && isset($r['errors'][(string) $a4]));
    $r = $s->add($cat1, [$cm], $actor);
    $check('an entry of the wrong type is refused', $r['success'] === false && isset($r['errors'][(string) $cm]));
    $r = $s->add($cat2, [$cf], $actor);
    $check("an entry that does not match the category's filter is refused", $r['success'] === false && isset($r['errors'][(string) $cf]));
    $r = $s->add($cat1, [$a1, $a2], $actor);
    $check('eligible entries are added', $r['success'] === true && $r['added'] === 2);
    $check('adding is audited', $audit('anaa.shortlist.added', $cat1) === 1);
    $r = $s->add($cat1, [$a1], $actor);
    $check('a duplicate is refused', $r['success'] === false && isset($r['errors'][(string) $a1]));
    $r = $s->add($cat1, [$a3, $a4], $actor);
    $count = (int) $one('SELECT COUNT(*) FROM anaa_potential_nominees WHERE category_id = ?', [$cat1]);
    $check('a batch with one bad entry adds nothing (all or nothing)', $r['success'] === false && $count === 2);
    $r = $s->add($cat1, [$a3], $actor);
    $check('the third candidate is accepted', $r['success'] === true);
    $r = $s->add($cat1, [$a5], $actor);
    $check("the category's shortlist limit is enforced", $r['success'] === false && isset($r['errors']['limit']));
    $r = $s->remove($cat1, [$a3], $actor);
    $check('a candidate can be removed', $r['success'] === true && $r['removed'] === 1 && $audit('anaa.shortlist.removed', $cat1) === 1);
    $s->add($cat1, [$a3], $actor);

    $r = $s->picker($cat2, ['q' => 'ZZ Nom']);
    $titles = array_column($r['items'], 'title');
    $check('the picker offers only matching, eligible, unused entries',
        $r['success'] === true && $titles === ['ZZ Nom Male', 'ZZ Nom Male Two']);
    $r = $s->picker($cat1, ['q' => 'ZZ Nom Anime']);
    $check('the picker leaves out entries already on the shortlist and ineligible ones',
        array_column($r['items'], 'title') === ['ZZ Nom Anime Five']);

    $r = $s->list($edId);
    $first = $r['categories'][0];
    $check('list() reports counts, limits and the published flag',
        $r['published'] === false && $first['count'] === 3 && $first['minimum'] === 2 && $first['maximum'] === 3
        && $r['categories'][1]['count'] === 0 && $r['locked'] === false);

    $r = $s->publish($edId, $actor);
    $check('publishing is refused while a category has too few candidates',
        $r['success'] === false && isset($r['errors']['zz-best-male']) && !isset($r['errors']['zz-best-anime']));
    $s->add($cat2, [$cm], $actor);
    $r = $s->publish($edId, $plain);
    $check('a member cannot publish (403)', $r['success'] === false && $r['status'] === 403);
    $r = $s->publish($edId, $actor);
    $check('a complete shortlist publishes', $r['success'] === true && $r['categories'] === 2 && $r['candidates'] === 4);
    $check('publishing is audited and the edition records it',
        $audit('anaa.shortlist.published', $edId) === 1 && $e->get($edId)['shortlist_published_at'] !== null);
    $r = $s->add($cat2, [$cm2], $actor);
    $check('a published shortlist cannot be added to (409)', $r['success'] === false && $r['status'] === 409);
    $r = $s->remove($cat2, [$cm], $actor);
    $check('a published shortlist cannot be removed from (409)', $r['success'] === false && $r['status'] === 409);
    $r = $s->unpublish($edId, $actor);
    $check('it can be unpublished before nominations start', $r['success'] === true && $e->get($edId)['shortlist_published_at'] === null);
    $s->publish($edId, $actor);

    // ================= Starting nominations =================
    $r = $p->startNominations($edId, $actor);
    $keys = $r['success'] === false && isset($r['checklist']) ? array_column(array_filter($r['checklist'], fn ($i) => !$i['passed']), 'key') : [];
    $check('nominations cannot start without a nominations period', $keys === ['window']);
    $r = $p->checklist($edId, 'start_nominations');
    $check('the checklist reports it is not ready', $r['success'] === true && $r['ready'] === false);

    $sql("INSERT INTO anaa_phase_windows (edition_id, phase, first_day, last_day, opens_at, closes_at)
        VALUES (?, 'nominations', '2098-03-10', '2098-03-12', '2098-03-10 06:00:00', '2098-03-13 00:00:00')", [$edId]);

    $sql('UPDATE anaa_editions SET is_active = NULL WHERE id = ?', [$edId]);
    $r = $p->startNominations($edId, $actor);
    $check('only the active edition can start nominations', $r['success'] === false && in_array('active', array_column(array_filter($r['checklist'], fn ($i) => !$i['passed']), 'key'), true));
    $sql('UPDATE anaa_editions SET is_active = 1 WHERE id = ?', [$edId]);
    $s->unpublish($edId, $actor);
    $r = $p->startNominations($edId, $actor);
    $check('an unpublished shortlist blocks the start', $r['success'] === false && in_array('shortlist', array_column(array_filter($r['checklist'], fn ($i) => !$i['passed']), 'key'), true));
    $s->publish($edId, $actor);

    $r = $p->startNominations($edId, $plain);
    $check('a member cannot start nominations (403)', $r['success'] === false && $r['status'] === 403);
    $r = $p->startNominations($edId, $actor);
    $check('a ready edition moves to Nominations', $r['success'] === true && $e->get($edId)['phase'] === 'nominations');
    $check('the transition is recorded once and audited',
        (int) $one('SELECT COUNT(*) FROM anaa_phase_transitions WHERE edition_id = ?', [$edId]) === 1
        && $audit('anaa.phase.transitioned', $edId) === 1);
    $r = $p->startNominations($edId, $actor);
    $check('a repeated start is refused (409)', $r['success'] === false && $r['status'] === 409);
    $r = $s->add($cat2, [$cm2], $actor);
    $check('the shortlist stays locked once nominations are open', $r['success'] === false && $r['status'] === 409);

    // ================= Member nominations (fixed clock) =================
    $pn = fn (int $cat, int $entry): int => (int) $one('SELECT id FROM anaa_potential_nominees WHERE category_id = ? AND entry_id = ?', [$cat, $entry]);
    $pA1 = $pn($cat1, $a1);
    $pA2 = $pn($cat1, $a2);
    $pCM = $pn($cat2, $cm);
    $rows = fn (int $user, int $cat): int => (int) $one('SELECT COUNT(*) FROM anaa_nominations WHERE user_id = ? AND category_id = ?', [$user, $cat]);
    $uid = (int) $u1['id'];

    $r = $n->submit($u1, 'zz-best-anime', $pA1, $at('2098-03-09 12:00:00'));
    $check('before the period opens: refused with the opening time',
        $r['success'] === false && $r['status'] === 409 && $r['next_opens_at'] === '2098-03-10T06:00:00Z');
    $r = $n->submit($u1, 'zz-best-anime', $pA1, $at('2098-03-10 05:59:59'));
    $check('05:59:59 on the first day is still closed', $r['success'] === false);

    $r = $n->submit($u1, 'zz-best-anime', $pA1, $at('2098-03-10 06:00:00'));
    $check('06:00:00 accepts the nomination',
        $r['success'] === true && $r['day'] === '2098-03-10' && $r['already_submitted'] === false
        && $r['next_opens_at'] === '2098-03-11T06:00:00Z' && $rows($uid, $cat1) === 1);
    $r = $n->submit($u1, 'zz-best-anime', $pA1, $at('2098-03-10 08:00:00'));
    $check('the same request replayed is a harmless success with no second row',
        $r['success'] === true && $r['already_submitted'] === true && $rows($uid, $cat1) === 1);
    $r = $n->submit($u1, 'zz-best-anime', $pA2, $at('2098-03-10 09:00:00'));
    $check('a different candidate in the same category the same day is refused (409)',
        $r['success'] === false && $r['status'] === 409 && $r['nominated'] === $pA1 && $rows($uid, $cat1) === 1);
    $r = $n->submit($u1, 'zz-best-male', $pCM, $at('2098-03-10 09:00:00'));
    $check('another category the same day is not locked', $r['success'] === true && $rows($uid, $cat2) === 1);
    $r = $n->submit($u1, 'zz-best-anime', $pA2, $at('2098-03-10 23:59:59'));
    $check('23:59:59 is still the same UTC day, so still locked', $r['success'] === false && $r['status'] === 409);
    $r = $n->submit($u1, 'zz-best-anime', $pA2, $at('2098-03-11 02:00:00'));
    $check('between windows (00:00 to 06:00 UTC) is refused', $r['success'] === false && $r['next_opens_at'] === '2098-03-11T06:00:00Z');
    $r = $n->submit($u1, 'zz-best-anime', $pA2, $at('2098-03-11 06:00:00'));
    $check('the next UTC day accepts a new nomination as a separate record',
        $r['success'] === true && $r['day'] === '2098-03-11' && $rows($uid, $cat1) === 2);
    $r = $n->submit($u2, 'zz-best-anime', $pA1, $at('2098-03-11 23:59:59'));
    $check('another member can nominate on the same day', $r['success'] === true);
    $r = $n->submit($u3, 'zz-best-anime', $pA1, $at('2098-03-12 23:59:59'));
    $check('the last second of the last day is accepted and nothing reopens after it',
        $r['success'] === true && $r['next_opens_at'] === null);
    $r = $n->submit($u3, 'zz-best-male', $pCM, $at('2098-03-13 00:00:00'));
    $check('the closing instant is closed', $r['success'] === false && $r['status'] === 409);

    $r = $n->submit($banned, 'zz-best-anime', $pA1, $at('2098-03-11 10:00:00'));
    $check('a banned member is refused (403)', $r['success'] === false && $r['status'] === 403);
    $r = $n->submit($suspended, 'zz-best-anime', $pA1, $at('2098-03-11 10:00:00'));
    $check('a suspended member is refused (403)', $r['success'] === false && $r['status'] === 403);
    $r = $n->submit($u3, 'zz-best-anime', 999999999, $at('2098-03-11 10:00:00'));
    $check('an unknown candidate is refused', $r['success'] === false && $r['status'] === 422);
    $r = $n->submit($u3, 'zz-best-anime', $pCM, $at('2098-03-11 10:00:00'));
    $check("another category's candidate id is refused", $r['success'] === false && $r['status'] === 422);
    $r = $n->submit($u3, 'no-such-category', $pA1, $at('2098-03-11 10:00:00'));
    $check('an unknown category is a 404', $r['success'] === false && $r['status'] === 404);
    $r = $n->submit($u3, 'zz-best-anime', 'abc', $at('2098-03-11 10:00:00'));
    $check('a malformed candidate id is refused', $r['success'] === false && $r['status'] === 422);
    $r = $n->submit($u3, ['x'], $pA1, $at('2098-03-11 10:00:00'));
    $check('a malformed category is refused', $r['success'] === false && $r['status'] === 422);

    $sql("UPDATE anaa_editions SET phase = 'voting' WHERE id = ?", [$edId]);
    $r = $n->submit($u3, 'zz-best-anime', $pA1, $at('2098-03-11 10:00:00'));
    $check('nominations are refused when the edition is not in the nominations phase', $r['success'] === false && $r['status'] === 409);
    $sql("UPDATE anaa_editions SET phase = 'nominations' WHERE id = ?", [$edId]);
    $sql('UPDATE anaa_editions SET shortlist_published_at = NULL WHERE id = ?', [$edId]);
    $r = $n->submit($u3, 'zz-best-anime', $pA1, $at('2098-03-11 10:00:00'));
    $check('nominations are refused without a published shortlist', $r['success'] === false && $r['status'] === 409);
    $sql("UPDATE anaa_editions SET shortlist_published_at = '2098-01-01 00:00:00' WHERE id = ?", [$edId]);
    $sql('UPDATE anaa_editions SET is_active = NULL WHERE id = ?', [$edId]);
    $r = $n->submit($u3, 'zz-best-anime', $pA1, $at('2098-03-11 10:00:00'));
    $check('nominations are refused without an active edition', $r['success'] === false && $r['status'] === 409);
    $sql('UPDATE anaa_editions SET is_active = 1 WHERE id = ?', [$edId]);
    $sql("UPDATE anaa_phase_windows SET closed_early_at = '2098-03-11 12:00:00' WHERE edition_id = ?", [$edId]);
    $r = $n->submit($u3, 'zz-best-anime', $pA1, $at('2098-03-11 13:00:00'));
    $check('an early close ends nominations at once', $r['success'] === false && $r['status'] === 409);
    $sql('UPDATE anaa_phase_windows SET closed_early_at = NULL WHERE edition_id = ?', [$edId]);

    $r = $n->status($u1, $at('2098-03-11 10:00:00'));
    $check('status() reports today\'s locked categories for this member',
        $r['success'] === true && $r['day'] === '2098-03-11' && $r['submitted_today'] === ['zz-best-anime' => $pA2]
        && $r['edition']['phase'] === 'nominations' && $r['window']['accepting'] === true);
    $r = $n->status($u2, $at('2098-03-10 10:00:00'));
    $check('status() is scoped to the member and the day', $r['submitted_today'] === []);
    $sql('UPDATE anaa_editions SET is_active = NULL WHERE id = ?', [$edId]);
    $check('status() copes with no active edition', $n->status($u1, $at('2098-03-11 10:00:00'))['edition'] === null);
    $sql('UPDATE anaa_editions SET is_active = 1 WHERE id = ?', [$edId]);

    // ================= Database guarantees =================
    try {
        $pdo->exec("INSERT INTO anaa_nominations (edition_id, category_id, potential_nominee_id, user_id, nomination_day)
            VALUES ({$edId}, {$cat1}, {$pA2}, {$uid}, '2098-03-11')");
        $duplicate = false;
    } catch (PDOException) {
        $duplicate = true;
    }

    $check('the database itself refuses a second nomination for a member, category and day', $duplicate);

    try {
        $pdo->exec("DELETE FROM anaa_potential_nominees WHERE id = {$pA1}");
        $deleted = true;
    } catch (PDOException) {
        $deleted = false;
    }

    $check('a candidate that has nominations cannot be deleted', $deleted === false);
    $r = $c->delete($cat1, $actor);
    $check('a category in use cannot be deleted (409)', $r['success'] === false && $r['status'] === 409);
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