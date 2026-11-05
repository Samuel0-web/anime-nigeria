<?php
/**
 * Exercises the Help Centre services against the real database with throwaway data, then removes it.
 *
 *   php bin/help-verify.php
 */
require_once __DIR__ . '/../bootstrap.php';

use App\Database\Database;
use App\Services\HelpAdminService;
use App\Services\HelpService;
use App\Support\FileCache;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

$pass = $fail = 0;
$check = static function (bool $ok, string $label) use (&$pass, &$fail): void {
    $ok ? $pass++ : $fail++;
    echo ($ok ? '  ok    ' : '  FAIL  ') . $label . "\n";
};

$db = Database::connection();
$tag = bin2hex(random_bytes(4));
$admin = HelpAdminService::make();
$help = HelpService::make();
$cache = new FileCache(STORAGE_PATH . '/cache');
$users = [];
$categoryId = 0;
$articleIds = [];

$mkUser = static function (string $n) use ($db, $tag, &$users): int {
    $db->prepare('INSERT INTO users (fullname, username, email) VALUES (?, ?, ?)')
        ->execute(['Help Verify', "hv_{$tag}{$n}", "hv-{$tag}{$n}@example.invalid"]);

    return $users[] = (int) $db->lastInsertId();
};
$slugs = static fn (array $items): array => array_column($items, 'slug');
$fresh = static function () use ($cache): void {
    $cache->invalidate(HelpService::NS_CONTENT);
    $cache->invalidate(HelpService::NS_POPULAR);
};
$seconds = static fn (int $article, int $user): int => (int) $db->query("SELECT COALESCE(SUM(seconds), 0) FROM help_article_reads
    WHERE article_id = $article AND user_id = $user")->fetchColumn();
$qualified = static fn (int $article, int $user): bool => (int) $db->query("SELECT COUNT(*) FROM help_article_reads
    WHERE article_id = $article AND user_id = $user AND qualified = 1")->fetchColumn() > 0;

try {
    $u1 = $mkUser('a');
    $u2 = $mkUser('b');
    $u3 = $mkUser('c');

    echo "Categories and icons\n";
    $bad = $admin->createCategory(['name' => "Verify {$tag}", 'icon' => 'fa-not-allowed']);
    $check($bad['success'] === false && isset($bad['errors']['icon']), 'an icon outside the allowlist is rejected');
    $cat = $admin->createCategory(['name' => "Verify {$tag}", 'description' => 'Temporary', 'icon' => 'fa-user']);
    $categoryId = (int) ($cat['id'] ?? 0);
    $check($cat['success'] === true && $categoryId > 0, 'a category is created hidden by default');
    $check(!in_array("verify-{$tag}", $slugs($help->categories()), true), 'a hidden category is not listed to members');

    echo "\nDrafts and publishing\n";
    $word = 'zorbquux' . $tag;
    $r = $admin->createArticle(['title' => "How to {$word} things", 'category_id' => $categoryId], $u1);
    $a1 = (int) ($r['article']['id'] ?? 0);
    $articleIds[] = $a1;
    $slug = $r['article']['slug'] ?? '';
    $check($r['success'] === true && $r['article']['status'] === 'draft' && $r['article']['slug_locked'] === false,
        'a draft is created from the title with an unlocked slug');
    $check($help->article($slug) === null, 'a draft is not public');
    $pub = $admin->publish($a1);
    $check($pub['success'] === false && isset($pub['errors']['description']) && isset($pub['errors']['content_html']),
        'publishing needs a description and content');
    $callout = '<h2>Steps</h2><p>Do the <strong>thing</strong>.</p><aside data-callout="note" onclick="x()"><p>Careful here.</p></aside><p><script>x()</script>End</p>';
    $s = $admin->saveArticle($a1, ['description' => 'A temporary verification article.', 'content_html' => $callout,
        'tags' => ['verify', "tag {$tag}"]]);
    $check($s['success'] === true && str_contains($s['article']['content_html'], '<aside data-callout="note"><p>Careful here.</p></aside>')
        && !str_contains($s['article']['content_html'], 'onclick') && !str_contains($s['article']['content_html'], 'script'),
        'saving sanitises the body and keeps only the clean callout');
    $check($admin->publish($a1)['success'] === true, 'a complete article publishes');
    $check($help->article($slug) === null, 'an article in a hidden category stays invisible (independent states)');
    $check($help->category("verify-{$tag}") === null && $help->search($word)['items'] === [], 'and is absent from the category page and search');
    $check($admin->updateCategory($categoryId, ['is_published' => true])['success'] === true, 'publishing the category');
    $payload = $help->article($slug);
    $check($payload !== null && str_contains($payload['content_html'], 'class="akd-article__note"')
        && !array_key_exists('read_seconds', $payload), 'the article is public, decorated, and exposes no reading-time field');
    $check(in_array("verify-{$tag}", $slugs($help->categories()), true), 'the category is listed once it has a published article');
    $check(array_column($help->category("verify-{$tag}")['articles'], 'slug') === [$slug], 'the category page lists the article');

    echo "\nSlug lock and in-place editing\n";
    $lock = $admin->saveArticle($a1, ['slug' => 'something-else']);
    $check($lock['success'] === false && isset($lock['errors']['slug']), 'the slug is locked after first publication');
    $help->article($slug);
    $edit = $admin->saveArticle($a1, ['title' => "How to {$word} better"]);
    $check($edit['success'] === true && $help->article($slug)['title'] === "How to {$word} better", 'a save updates the live version and clears the cache');
    $empty = $admin->saveArticle($a1, ['description' => '']);
    $check($empty['success'] === false, 'a published article cannot be saved into an unpublishable state');
    $un = $admin->unpublish($a1);
    $check($un['success'] === true && $help->article($slug) === null && $un['article']['slug_locked'] === true,
        'unpublishing returns it to draft, makes it unavailable, and keeps the slug locked');
    $admin->publish($a1);
    $d = $admin->createArticle(['title' => "Draft {$tag} one", 'category_id' => $categoryId], $u1);
    $articleIds[] = (int) $d['article']['id'];
    $moved = $admin->saveArticle((int) $d['article']['id'], ['slug' => "my-draft-{$tag}"]);
    $check($moved['success'] === true && $moved['article']['slug'] === "my-draft-{$tag}", 'a draft slug stays editable');

    echo "\nSearch\n";
    $cache->invalidate(HelpService::NS_CONTENT);
    $hit = $help->search($word);
    $check(in_array($slug, $slugs($hit['items']), true), 'full-text search finds the published article by title');
    $check(in_array($slug, $slugs($help->search("how do I {$word}")['items']), true), 'stopwords in the query do not break the match');
    $check($help->search('a')['items'] === [], 'a one-character query returns nothing');
    $check(in_array($slug, $slugs($help->search(substr($tag, 0, 2) . ' ' . $word)['items']), true), 'a short term next to a real one is ignored, not required');
    $check(in_array($slug, $slugs($help->search(substr($word, 0, 2))['items']), true), 'a query of only short terms falls back to LIKE and still finds the title');
    $check(count($help->search($word)['items']) <= HelpService::MAX_RESULTS, 'results are capped at eight');
    $check(!in_array("my-draft-{$tag}", $slugs($help->search("draft {$tag}")['items']), true), 'a draft never appears in search');

    echo "\nReading time and Popular\n";
    $db->exec("UPDATE help_articles SET read_seconds = 100 WHERE id = $a1");
    $t = time();
    $help->heartbeat($u1, $slug, $t);
    $check($seconds($a1, $u1) === 0, 'the first beat of a day earns nothing');
    $help->heartbeat($u1, $slug, $t + 2);
    $help->heartbeat($u1, $slug, $t + 3);
    $check($seconds($a1, $u1) === 0, 'beats closer than five seconds earn nothing (spamming does not help)');
    foreach ([10, 20, 30] as $off) {
        $help->heartbeat($u1, $slug, $t + $off);
    }
    $check($seconds($a1, $u1) === 30 && !$qualified($a1, $u1), 'credit follows real elapsed time (30 s, still under the 40 s threshold)');
    $help->heartbeat($u1, $slug, $t + 40);
    $check($qualified($a1, $u1), 'reaching 40% of the reading time qualifies the read');
    $fresh();
    $check(!in_array($slug, $slugs($help->popular()), true), 'one qualified reader is not enough for Popular');
    foreach ([0, 10, 20, 30, 40, 50] as $off) {
        $help->heartbeat($u2, $slug, $t + $off);
    }
    $fresh();
    $check($qualified($a1, $u2) && in_array($slug, $slugs($help->popular()), true), 'two distinct qualified readers put it in Popular');
    $help->heartbeat($u3, $slug, $t);
    $help->heartbeat($u3, $slug, $t + 1000);
    $check($seconds($a1, $u3) === 12 && !$qualified($a1, $u3), 'a long silence earns at most the cap');
    $db->exec("UPDATE help_articles SET read_seconds = 5 WHERE id = $a1");
    $day = $t + 2 * 86400;
    $help->heartbeat($u3, $slug, $day);
    $help->heartbeat($u3, $slug, $day + 8);
    $dayRow = static fn (string $col): int => (int) $db->query("SELECT $col FROM help_article_reads
        WHERE article_id = $a1 AND user_id = $u3 AND read_date = '" . gmdate('Y-m-d', $day) . "'")->fetchColumn();
    $check($dayRow('seconds') === 8 && $dayRow('qualified') === 0, 'a short article still needs the ten-second floor: 8 s is not enough');
    $help->heartbeat($u3, $slug, $day + 16);
    $check($dayRow('qualified') === 1 && $dayRow('seconds') === 16, 'and qualifies once the floor is passed (16 s)');
    $admin->updateCategory($categoryId, ['is_published' => false]);
    $check($help->heartbeat($u1, $slug)['success'] === false && !in_array($slug, $slugs($help->popular()), true),
        'a hidden category stops heartbeats and drops the article from Popular');
    $admin->updateCategory($categoryId, ['is_published' => true]);

    echo "\nFeedback\n";
    $f = $help->feedback($u1, $slug, false, 'Missing the part about ' . $tag);
    $check($f['success'] === true, 'a No vote with a comment is stored');
    $f = $help->feedback($u1, $slug, true, 'ignored');
    $row = $help->myFeedback($u1, $slug);
    $check($f['success'] === true && $row['helpful'] === true && $row['comment'] === null, 're-voting updates the same row and clears the comment');
    $check((int) $db->query("SELECT COUNT(*) FROM help_article_feedback WHERE article_id = $a1 AND user_id = $u1")->fetchColumn() === 1, 'there is one row per member per article');
    $long = $help->feedback($u2, $slug, false, str_repeat('x', 1001));
    $check($long['success'] === false && isset($long['errors']['comment']), 'a comment over 1,000 characters is rejected');
    $help->feedback($u2, $slug, false, 'Needs screenshots');
    $summary = $admin->feedback($a1);
    $check($summary['helpful'] === 1 && $summary['not_helpful'] === 1 && count($summary['comments']) === 1
        && !array_key_exists('user_id', $summary['comments'][0]), 'admins see counts and anonymous comments');
    $check($help->feedback($u1, 'no-such-article', true, null)['status'] === 404, 'feedback on an unknown article is refused');

    echo "\nCategory order and deletion\n";
    $second = $admin->createCategory(['name' => "Verify {$tag} two", 'icon' => 'fa-bell']);
    $ids = array_column($admin->listCategories()['items'], 'id');
    $mine = array_values(array_intersect($ids, [$categoryId, (int) $second['id']]));
    $reordered = array_merge(array_diff($ids, $mine), array_reverse($mine));
    $admin->reorderCategories($reordered);
    $now = array_column($admin->listCategories()['items'], 'id');
    $check(array_slice($now, -2) === array_reverse($mine), 'reordering saves the new order');
    $check($admin->reorderCategories([1])['success'] === false, 'reordering with a partial list is refused');
    $check($admin->deleteCategories([$categoryId])['success'] === false, 'a category with articles cannot be deleted');
    $check($admin->deleteCategories([(int) $second['id']])['success'] === true, 'an empty category can be deleted');

    echo "\nPreview\n";
    $pv = $admin->preview(['content_html' => $callout]);
    $check($pv['success'] === true && str_contains($pv['html'], 'akd-article__note') && !str_contains($pv['html'], 'script'), 'the preview matches what members would see');
} finally {
    foreach ($articleIds as $id) {
        $db->exec('DELETE FROM help_articles WHERE id = ' . $id);
    }

    $db->exec("DELETE FROM help_categories WHERE name LIKE 'Verify {$tag}%'");

    foreach ($users as $id) {
        $db->exec('DELETE FROM users WHERE id = ' . $id);
    }

    $cache->invalidate(HelpService::NS_CONTENT);
    $cache->invalidate(HelpService::NS_POPULAR);
}

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);