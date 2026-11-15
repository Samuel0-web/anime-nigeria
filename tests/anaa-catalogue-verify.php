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
use App\Services\Awards\EditionService;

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

$member = ['id' => 1, 'role' => 'member'];
$sql = function (string $statement, array $params = []) use ($pdo): void {
    $pdo->prepare($statement)->execute($params);
};
$audit = function (string $action, int $resourceId) use ($pdo): int {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM admin_audit_logs WHERE action = ? AND resource_id = ?');
    $stmt->execute([$action, (string) $resourceId]);
    return (int) $stmt->fetchColumn();
};

$pdo->beginTransaction();

try {
    $e = EditionService::make();
    $c = CategoryService::make();
    $k = CatalogueService::make();

    // ================= Categories =================
    $edId = (int) $e->create(['award_year' => 2095], $actor)['edition']['id'];

    $r = $c->create($edId, ['name' => 'Best Anime', 'entry_type' => 'anime'], [], $member);
    $check('a member cannot create a category (403)', $r['success'] === false && $r['status'] === 403);

    $r = $c->create($edId, ['name' => 'Best Anime', 'entry_type' => 'anime'], [], $actor);
    $c1 = $r['category'] ?? [];
    $c1Id = (int) ($c1['id'] ?? 0);
    $check('a category is created', $r['success'] === true && $c1Id > 0);
    $check('slug is derived from the name, position 1, defaults applied',
        $c1['slug'] === 'best-anime' && $c1['position'] === 1 && $c1['accent'] === 'gold'
        && $c1['is_active'] === true && $c1['featured'] === false && $c1['filter'] === null);
    $check('effective limits fall back to the edition defaults',
        $c1['effective_shortlist_limit'] === 15 && $c1['effective_official_limit'] === 5);
    $check('creation is audited', $audit('anaa.category.created', $c1Id) === 1);

    $r = $c->create($edId, ['name' => 'Best Male Character', 'entry_type' => 'character',
        'filter' => ['gender' => 'male'], 'accent' => 'teal', 'shortlist_limit' => 20, 'official_limit' => 5], [], $actor);
    $c2Id = (int) ($r['category']['id'] ?? 0);
    $check('a filtered category with its own limits is created',
        $r['success'] === true && $r['category']['filter'] === ['gender' => 'male']
        && $r['category']['position'] === 2 && $r['category']['effective_shortlist_limit'] === 20);

    $r = $c->create($edId, ['name' => 'Best Opening', 'slug' => 'best-opening', 'entry_type' => 'openingEnding',
        'filter' => ['kind' => 'opening']], [], $actor);
    $c3Id = (int) ($r['category']['id'] ?? 0);
    $check('an explicit slug is accepted', $r['success'] === true && $r['category']['slug'] === 'best-opening');

    $r = $c->create($edId, ['name' => 'Best Anime', 'entry_type' => 'anime'], [], $actor);
    $check('a duplicate slug is rejected', $r['success'] === false && isset($r['errors']['slug']));
    $r = $c->create($edId, ['name' => 'Pink', 'entry_type' => 'anime', 'accent' => 'pink'], [], $actor);
    $check('an unknown accent is rejected', $r['success'] === false && isset($r['errors']['accent']));
    $r = $c->create($edId, ['name' => 'Odd One', 'entry_type' => 'anime', 'filter' => ['colour' => 'red']], [], $actor);
    $check('an unknown filter option is rejected', $r['success'] === false && isset($r['errors']['filter']));
    $r = $c->create($edId, ['name' => 'Odd Two', 'entry_type' => 'anime', 'filter' => ['gender' => 'male']], [], $actor);
    $check('a filter option from another entry type is rejected', $r['success'] === false && isset($r['errors']['filter']));
    $r = $c->create($edId, ['name' => 'Odd Three', 'entry_type' => 'character', 'filter' => ['gender' => 'robot']], [], $actor);
    $check('an invalid filter value is rejected', $r['success'] === false && isset($r['errors']['filter']));
    $r = $c->create($edId, ['name' => 'Odd Four', 'entry_type' => 'anime', 'official_limit' => 30], [], $actor);
    $check('official nominees above the shortlist size are rejected', $r['success'] === false && isset($r['errors']['official_limit']));
    $r = $c->create($edId, ['name' => 'X', 'entry_type' => 'anime'], [], $actor);
    $check('a one-character name is rejected', $r['success'] === false && isset($r['errors']['name']));
    $r = $c->create($edId, ['name' => 'No Type'], [], $actor);
    $check('the entry type is required', $r['success'] === false && isset($r['errors']['entry_type']));
    $r = $c->create($edId, ['name' => '!!!', 'entry_type' => 'anime'], [], $actor);
    $check('a name with no usable slug needs an explicit one', $r['success'] === false && isset($r['errors']['slug']));

    $r = $c->reorder($edId, [$c3Id, $c1Id, $c2Id], $actor);
    $names = array_column($c->list($edId)['items'], 'name');
    $check('reorder saves the new order', $r['success'] === true
        && $names === ['Best Opening', 'Best Anime', 'Best Male Character']);
    $r = $c->reorder($edId, [$c1Id, $c2Id], $actor);
    $check('a reorder missing a category is refused (409)', $r['success'] === false && $r['status'] === 409);
    $r = $c->reorder($edId, [$c1Id, $c1Id, $c2Id], $actor);
    $check('a reorder with a repeated id is refused', $r['success'] === false);
    $check('reordering is audited', $audit('anaa.category.reordered', $edId) === 1);

    $r = $c->update($c1Id, ['name' => 'Best Anime Series', 'blurb' => 'The series of the year.', 'featured' => true], [], $actor);
    $check('an update saves and keeps the slug',
        $r['success'] === true && $r['category']['slug'] === 'best-anime' && $r['category']['featured'] === true
        && $r['category']['blurb'] === 'The series of the year.');
    $check('the update is audited', $audit('anaa.category.updated', $c1Id) === 1);
    $r = $c->update($c1Id, ['blurb' => 'The series of the year.'], [], $actor);
    $check('an unchanged save reports no changes and writes no audit row',
        ($r['message'] ?? '') === 'No changes to save.' && $audit('anaa.category.updated', $c1Id) === 1);
    $r = $c->update($c1Id, ['entry_type' => 'fight'], [], $actor);
    $check('the entry type cannot change', $r['success'] === false && isset($r['errors']['entry_type']));
    $r = $c->update($c1Id, ['slug' => 'best-opening'], [], $actor);
    $check('changing to an existing slug is rejected', $r['success'] === false && isset($r['errors']['slug']));
    $r = $c->update($c1Id, ['name' => 'Whatever'], [], $member);
    $check('a member cannot update a category (403)', $r['success'] === false && $r['status'] === 403);
    $r = $c->update(999999999, ['name' => 'Whatever'], [], $actor);
    $check('an unknown category is a 404', $r['success'] === false && $r['status'] === 404);

    $r = $c->delete($c3Id, $actor);
    $check('a category can be deleted before nominations open',
        $r['success'] === true && count($c->list($edId)['items']) === 2 && $audit('anaa.category.deleted', $c3Id) === 1);

    $sql("UPDATE anaa_editions SET phase = 'nominations' WHERE id = ?", [$edId]);
    $r = $c->create($edId, ['name' => 'Late Category', 'entry_type' => 'anime'], [], $actor);
    $check('no category can be added once nominations open (409)', $r['success'] === false && $r['status'] === 409);
    $r = $c->delete($c1Id, $actor);
    $check('no category can be deleted once nominations open (409)', $r['success'] === false && $r['status'] === 409);
    $r = $c->update($c1Id, ['slug' => 'new-slug'], [], $actor);
    $check('the slug locks once nominations open', $r['success'] === false && isset($r['errors']['slug']));
    $r = $c->update($c1Id, ['is_active' => false], [], $actor);
    $check('the active flag locks once nominations open', $r['success'] === false && isset($r['errors']['is_active']));
    $r = $c->update($c2Id, ['filter' => ['gender' => 'female']], [], $actor);
    $check('the filter locks once nominations open', $r['success'] === false && isset($r['errors']['filter']));
    $r = $c->update($c2Id, ['shortlist_limit' => 25], [], $actor);
    $check('the shortlist limit locks once nominations open', $r['success'] === false && isset($r['errors']['shortlist_limit']));
    $r = $c->update($c1Id, ['name' => 'Best Anime of the Year', 'description' => 'Updated copy'], [], $actor);
    $check('name and description stay editable', $r['success'] === true);
    $r = $c->update($c2Id, ['official_limit' => 4], [], $actor);
    $check('the official limit stays editable during nominations', $r['success'] === true && $r['category']['official_limit'] === 4);
    $r = $c->reorder($edId, [$c2Id, $c1Id], $actor);
    $check('reordering stays possible during nominations', $r['success'] === true);

    $sql("UPDATE anaa_editions SET phase = 'voting' WHERE id = ?", [$edId]);
    $r = $c->update($c2Id, ['official_limit' => 3], [], $actor);
    $check('the official limit locks when voting begins', $r['success'] === false && isset($r['errors']['official_limit']));
    $sql("UPDATE anaa_editions SET phase = 'winners' WHERE id = ?", [$edId]);
    $r = $c->update($c1Id, ['name' => 'Changed'], [], $actor);
    $check('a winners-phase edition cannot change its categories (409)', $r['success'] === false && $r['status'] === 409);
    $r = $c->reorder($edId, [$c1Id, $c2Id], $actor);
    $check('a winners-phase edition cannot be reordered (409)', $r['success'] === false && $r['status'] === 409);

    // ================= Catalogue =================
    $ed2 = (int) $e->create(['award_year' => 2096], $actor)['edition']['id'];

    $r = $k->create(['entry_type' => 'anime', 'title' => 'ZZ Test Frieren'], [], $member);
    $check('a member cannot create an entry (403)', $r['success'] === false && $r['status'] === 403);

    $r = $k->create(['entry_type' => 'anime', 'title' => 'ZZ Test Frieren', 'release_date' => '2025-10-01',
        'attributes' => ['studio' => 'Madhouse', 'format' => 'TV Series', 'genres' => ['Fantasy', 'Adventure', 'fantasy']]], [], $actor);
    $a1 = (int) ($r['entry']['id'] ?? 0);
    $check('an anime is created', $r['success'] === true && $a1 > 0);
    $check('genres are cleaned and de-duplicated case-insensitively',
        $r['entry']['attributes']['genres'] === ['Fantasy', 'Adventure'] && $r['entry']['attributes']['studio'] === 'Madhouse');
    $check('entry creation is audited', $audit('anaa.entry.created', $a1) === 1);

    $r = $k->create(['entry_type' => 'anime', 'title' => '  zz  TEST frieren '], [], $actor);
    $check('a duplicate title (case and spacing) is rejected', $r['success'] === false && isset($r['errors']['title']));
    $r = $k->create(['entry_type' => 'anime', 'title' => 'ZZ Test Other', 'release_date' => '2024-12-31'], [], $actor);
    $a2 = (int) ($r['entry']['id'] ?? 0);
    $r = $k->create(['entry_type' => 'anime', 'title' => 'ZZ Test Third', 'release_date' => '2025-03-03'], [], $actor);
    $a3 = (int) ($r['entry']['id'] ?? 0);
    $r = $k->create(['entry_type' => 'anime', 'title' => 'ZZ Test Undated'], [], $actor);
    $a4 = (int) ($r['entry']['id'] ?? 0);
    $check('more anime are created', $a2 > 0 && $a3 > 0 && $a4 > 0);

    $r = $k->create(['entry_type' => 'character', 'title' => 'ZZ Test Hero', 'attributes' => ['gender' => 'female', 'role' => 'lead']], [], $actor);
    $check('a character needs an anime', $r['success'] === false && isset($r['errors']['parent_entry_id']));
    $r = $k->create(['entry_type' => 'character', 'title' => 'ZZ Test Hero', 'parent_entry_id' => $a1,
        'attributes' => ['gender' => 'robot', 'role' => 'lead']], [], $actor);
    $check('an invalid gender is rejected', $r['success'] === false && isset($r['errors']['attributes']));
    $r = $k->create(['entry_type' => 'character', 'title' => 'ZZ Test Hero', 'parent_entry_id' => $a1,
        'attributes' => ['gender' => 'female']], [], $actor);
    $check('a character needs a role as well', $r['success'] === false && isset($r['errors']['attributes']));
    $r = $k->create(['entry_type' => 'character', 'title' => 'ZZ Test Hero', 'parent_entry_id' => $a1,
        'attributes' => ['gender' => 'female', 'role' => 'lead']], [], $actor);
    $ch1 = (int) ($r['entry']['id'] ?? 0);
    $check('a character is created under its anime', $r['success'] === true && $r['entry']['parent_title'] === 'ZZ Test Frieren');

    $r = $k->create(['entry_type' => 'character', 'title' => 'ZZ Test Hero', 'parent_entry_id' => $a1,
        'attributes' => ['gender' => 'female', 'role' => 'lead']], [], $actor);
    $check('the same character twice under one anime is rejected', $r['success'] === false && isset($r['errors']['title']));
    $r = $k->create(['entry_type' => 'character', 'title' => 'ZZ Test Hero', 'parent_entry_id' => $a2,
        'attributes' => ['gender' => 'female', 'role' => 'lead']], [], $actor);
    $ch2 = (int) ($r['entry']['id'] ?? 0);
    $check('the same name under another anime is allowed', $r['success'] === true && $ch2 > 0);
    $r = $k->create(['entry_type' => 'character', 'title' => 'ZZ Test Nested', 'parent_entry_id' => $ch1,
        'attributes' => ['gender' => 'male', 'role' => 'lead']], [], $actor);
    $check('a character cannot hang off another character', $r['success'] === false && isset($r['errors']['parent_entry_id']));
    $r = $k->create(['entry_type' => 'anime', 'title' => 'ZZ Test Child Anime', 'parent_entry_id' => $a1], [], $actor);
    $check('an anime cannot have a parent', $r['success'] === false && isset($r['errors']['parent_entry_id']));
    $r = $k->create(['entry_type' => 'fight', 'title' => 'ZZ Test Duel', 'parent_entry_id' => $a1, 'attributes' => ['kind' => 'moment']], [], $actor);
    $f1 = (int) ($r['entry']['id'] ?? 0);
    $check('a fight or moment is created', $r['success'] === true && $f1 > 0);

    // Update rules
    $r = $k->update($a1, ['description' => 'Updated description.', 'attributes' => ['studio' => 'Madhouse', 'genres' => ['Fantasy']]], [], $actor);
    $check('an entry can be updated', $r['success'] === true && $r['entry']['description'] === 'Updated description.'
        && $r['entry']['attributes']['genres'] === ['Fantasy'] && !isset($r['entry']['attributes']['format']));
    $r = $k->update($a1, ['description' => 'Updated description.'], [], $actor);
    $check('an unchanged entry save reports no changes', ($r['message'] ?? '') === 'No changes to save.');
    $r = $k->update($a1, ['entry_type' => 'fight'], [], $actor);
    $check('an entry type cannot change', $r['success'] === false && isset($r['errors']['entry_type']));
    $r = $k->update($a3, ['title' => 'zz test frieren'], [], $actor);
    $check('renaming onto an existing title is rejected', $r['success'] === false && isset($r['errors']['title']));
    $r = $k->update($ch2, ['parent_entry_id' => $a3], [], $actor);
    $check('the anime link can change while the entry is unused', $r['success'] === true && $r['entry']['parent_id'] === $a3);
    $r = $k->update($ch2, ['parent_entry_id' => $a2], [], $actor);

    // Search
    $r = $k->search(['q' => 'zz test'], null);
    $check('search finds entries by title', $r['success'] === true && $r['total'] === 7);
    $r = $k->search(['q' => '%'], null);
    $check('a typed % matches literally, not as a wildcard', $r['success'] === true && $r['total'] === 0);
    $r = $k->search(['q' => 'zz test', 'entry_type' => 'character'], null);
    $check('search filters by type', $r['total'] === 2);
    $r = $k->search(['q' => 'zz test', 'parent_id' => $a1], null);
    $check('search filters by anime', $r['total'] === 2);
    $r = $k->search(['entry_type' => 'bogus'], null);
    $check('an unknown type filter is rejected', $r['success'] === false);
    $r = $k->search(['status' => 'eligible'], null);
    $check('a status filter needs an edition', $r['success'] === false);

    // Eligibility
    $r = $k->setEligibility($ed2, $a1, ['eligible' => true], $actor);
    $check('eligibility needs the edition dates first', $r['success'] === false && isset($r['errors']['eligible']));
    $e->update($ed2, ['eligibility_start' => '2025-01-01', 'eligibility_end' => '2025-12-31'], $actor);
    $r = $k->setEligibility($ed2, $a1, ['eligible' => true, 'is_new' => true, 'note' => 'First season'], $actor);
    $check('an anime released inside the period becomes eligible',
        $r['success'] === true && $r['entry']['eligibility']['eligible'] === true
        && $r['entry']['eligibility']['is_new'] === true && $r['entry']['eligibility']['note'] === 'First season');
    $check('eligibility changes are audited', $audit('anaa.eligibility.updated', $ed2) >= 1);
    $r = $k->setEligibility($ed2, $a2, ['eligible' => true], $actor);
    $check('an anime released outside the period is refused', $r['success'] === false && isset($r['errors']['eligible']));
    $r = $k->setEligibility($ed2, $a4, ['eligible' => true], $actor);
    $check('an anime without a release date is refused', $r['success'] === false && isset($r['errors']['eligible']));
    $r = $k->setEligibility($ed2, $ch2, ['eligible' => true], $actor);
    $check('a character needs its anime to be eligible first', $r['success'] === false && isset($r['errors']['eligible']));
    $r = $k->setEligibility($ed2, $ch1, ['eligible' => true, 'is_new' => true], $actor);
    $check('a character under an eligible anime becomes eligible (is_new ignored)',
        $r['success'] === true && $r['entry']['eligibility']['eligible'] === true && $r['entry']['eligibility']['is_new'] === false);
    $r = $k->setEligibility($ed2, $ch1, ['eligible' => 'maybe'], $actor);
    $check('eligibility must be a clear yes or no', $r['success'] === false && isset($r['errors']['eligible']));

    $r = $k->update($ch1, ['parent_entry_id' => $a3], [], $actor);
    $check('the anime link is fixed once the entry has an eligibility row', $r['success'] === false && isset($r['errors']['parent_entry_id']));

    $r = $k->setEligibility($ed2, $a1, ['eligible' => false], $actor);
    $check('making an anime ineligible cascades to its characters', $r['success'] === true && $r['cascaded'] === 1);
    $r = $k->search(['parent_id' => $a1, 'status' => 'eligible'], $ed2);
    $check('the cascaded child is no longer eligible', $r['success'] === true && $r['total'] === 0);
    $r = $k->search(['parent_id' => $a1, 'status' => 'ineligible'], $ed2);
    $check('and shows up as ineligible', $r['total'] === 1);
    $r = $k->search(['q' => 'zz test', 'status' => 'unset'], $ed2);
    $check('entries with no decision show as unset', $r['success'] === true && $r['total'] >= 4);

    // Bulk
    $r = $k->setEligibilityBulk($ed2, [$ch1, $a1], true, $actor);
    $check('bulk accepts a character together with its anime in any order', $r['success'] === true && $r['updated'] === 2);
    $r = $k->setEligibilityBulk($ed2, [$a3, $a2], true, $actor);
    $check('a bulk with one invalid entry is refused with the reason per entry',
        $r['success'] === false && isset($r['errors'][(string) $a2]) && !isset($r['errors'][(string) $a3]));
    $r = $k->search(['status' => 'unset', 'q' => 'ZZ Test Third'], $ed2);
    $check('and nothing was changed for the valid entry (all or nothing)', $r['success'] === true && $r['total'] === 1);
    $r = $k->setEligibilityBulk($ed2, [$a3], 'maybe', $actor);
    $check('bulk needs a clear yes or no', $r['success'] === false);
    $r = $k->setEligibilityBulk($ed2, [], true, $actor);
    $check('bulk needs at least one entry', $r['success'] === false);
    $r = $k->setEligibilityBulk($ed2, [$a1], false, $actor);
    $check('bulk can mark entries ineligible and cascades', $r['success'] === true && $r['cascaded'] === 1);
    $check('bulk is audited', $audit('anaa.eligibility.bulk_updated', $ed2) === 2);

    // Archive
    $r = $k->setArchived($a3, true, $actor);
    $check('an entry can be archived', $r['success'] === true && $r['entry']['archived'] === true && $audit('anaa.entry.archived', $a3) === 1);
    $r = $k->search(['q' => 'ZZ Test Third'], null);
    $check('archived entries are hidden from search by default', $r['total'] === 0);
    $r = $k->search(['q' => 'ZZ Test Third', 'include_archived' => true], null);
    $check('and shown when asked for', $r['total'] === 1);
    $r = $k->setEligibility($ed2, $a3, ['eligible' => true], $actor);
    $check('an archived entry cannot become eligible', $r['success'] === false && isset($r['errors']['eligible']));
    $r = $k->create(['entry_type' => 'character', 'title' => 'ZZ Test Orphan', 'parent_entry_id' => $a3,
        'attributes' => ['gender' => 'male', 'role' => 'lead']], [], $actor);
    $check('a new character cannot be added to an archived anime', $r['success'] === false && isset($r['errors']['parent_entry_id']));
    $r = $k->setArchived($a3, false, $actor);
    $check('an entry can be restored', $r['success'] === true && $r['entry']['archived'] === false);

    // Phase locks
    $sql("UPDATE anaa_editions SET phase = 'nominations' WHERE id = ?", [$ed2]);
    $r = $k->setEligibility($ed2, $a3, ['eligible' => true], $actor);
    $check('eligibility is locked once nominations open (409)', $r['success'] === false && $r['status'] === 409);
    $r = $k->setEligibilityBulk($ed2, [$a3], true, $actor);
    $check('bulk eligibility is locked once nominations open (409)', $r['success'] === false && $r['status'] === 409);
    $r = $k->setEligibility($ed2, $a3, ['eligible' => true], $member);
    $check('a member cannot change eligibility (403)', $r['success'] === false && $r['status'] === 403);
    $r = $k->get($a1, $ed2);
    $check('get() returns an entry with its eligibility', $r['success'] === true && $r['entry']['eligibility'] !== null);
    $r = $k->get(999999999, null);
    $check('get() on an unknown entry is a 404', $r['success'] === false && $r['status'] === 404);
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

$left = (int) $pdo->query("SELECT COUNT(*) FROM anaa_entries WHERE title LIKE 'ZZ Test%'")->fetchColumn()
    + (int) $pdo->query('SELECT COUNT(*) FROM anaa_editions WHERE award_year IN (2095, 2096)')->fetchColumn();
$check('everything was rolled back', $left === 0);

echo PHP_EOL . "Passed: {$pass}, Failed: {$fail}" . PHP_EOL;
exit($fail === 0 ? 0 : 1);