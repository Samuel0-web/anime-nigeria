<?php
/**
 * Installs the first Help Centre content: hidden categories and DRAFT articles.
 *
 * Everything goes through HelpAdminService, so each article is sanitised, validated and slugged by the
 * same code the admin page uses. Safe to repeat and never destructive:
 *   - a category that already exists (matched by name) is left exactly as it is;
 *   - an article whose slug already exists is skipped, so admin edits are never overwritten;
 *   - nothing is ever published, made visible or deleted.
 *
 *   php database/seeders/install-help-content.php
 */
require_once __DIR__ . '/../../bootstrap.php';

use App\Database\Database;
use App\Models\HelpArticle;
use App\Services\HelpAdminService;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

$db = Database::connection();
$admin = HelpAdminService::make();
$articles = new HelpArticle($db);
$content = require __DIR__ . '/data/help-content.php';

$authorId = (int) $db->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn();

if ($authorId < 1) {
    fwrite(STDERR, "No admin account found. Create one first, then run this again.\n");
    exit(1);
}

echo "Author for the drafts: user #{$authorId}\n";

$failed = 0;
$stats = ['categories_created' => 0, 'categories_kept' => 0, 'articles_created' => 0, 'articles_kept' => 0];
$categoryIds = [];

echo "\nCategories\n";

foreach ($admin->listCategories()['items'] as $existing) {
    $categoryIds[mb_strtolower($existing['name'])] = (int) $existing['id'];
}

foreach ($content['categories'] as $category) {
    $key = mb_strtolower($category['name']);

    if (isset($categoryIds[$key])) {
        echo "  kept     {$category['name']}\n";
        $stats['categories_kept']++;
        continue;
    }

    $result = $admin->createCategory($category + ['is_published' => false]);

    if (empty($result['success'])) {
        echo "  FAILED   {$category['name']}: " . json_encode($result['errors'] ?? $result['message'] ?? $result) . "\n";
        $failed++;
        continue;
    }

    $categoryIds[$key] = (int) $result['id'];
    echo "  created  {$category['name']} (hidden)\n";
    $stats['categories_created']++;
}

echo "\nArticles\n";

foreach ($content['articles'] as $article) {
    $categoryId = $categoryIds[mb_strtolower($article['category'])] ?? 0;

    if ($categoryId < 1) {
        echo "  FAILED   {$article['slug']}: category '{$article['category']}' is missing\n";
        $failed++;
        continue;
    }

    if ($articles->slugTaken($article['slug'], null)) {
        echo "  kept     {$article['slug']}\n";
        $stats['articles_kept']++;
        continue;
    }

    $result = $admin->createArticle([
        'title'        => $article['title'],
        'slug'         => $article['slug'],
        'category_id'  => $categoryId,
        'description'  => $article['description'],
        'tags'         => $article['tags'],
        'content_html' => $article['html'],
    ], $authorId);

    if (empty($result['success'])) {
        echo "  FAILED   {$article['slug']}: " . json_encode($result['errors'] ?? $result['message'] ?? $result) . "\n";
        $failed++;
        continue;
    }

    echo "  draft    {$article['slug']}\n";
    $stats['articles_created']++;
}

echo "\n{$stats['categories_created']} categories created, {$stats['categories_kept']} kept; "
    . "{$stats['articles_created']} draft articles created, {$stats['articles_kept']} kept; {$failed} failed.\n";
echo "Nothing is published. Review each draft in /admin/help, then publish it and show its category.\n";

exit($failed > 0 ? 1 : 0);