<?php
namespace App\Services;

use App\Core\Logger;
use App\Database\Database;
use App\Models\HelpArticle;
use App\Models\HelpCategory;
use App\Models\HelpEngagement;
use App\Support\BlogTitle;
use App\Support\FileCache;
use App\Support\HelpHtml;
use PDO;

/**
 * Help Centre management. Admin-only: the API enforces the role, this class assumes it.
 * Articles are edited IN PLACE with an explicit save (no autosave, so nothing unsaved is ever public).
 * Publication states are independent: an article can be published inside a hidden category and stays
 * invisible until the category is published too. A slug is editable until the first publication.
 */
final class HelpAdminService {
    public const PAGE_SIZE = 20;
    /** The only icons a category may use (Font Awesome solid names). */
    public const ICONS = ['fa-user', 'fa-shield-halved', 'fa-images', 'fa-comment-dots', 'fa-bell', 'fa-flag',
        'fa-wrench', 'fa-medal', 'fa-gear', 'fa-circle-question', 'fa-lock', 'fa-envelope', 'fa-trophy',
        'fa-comments', 'fa-download', 'fa-globe', 'fa-clock'];

    private const NAME_PATTERN = '/^[\p{L}\p{N}][\p{L}\p{N} &\'’().,\/-]*$/u';
    private const TAG_PATTERN = '/^[\p{L}\p{N}][\p{L}\p{N} &+#.\-]*$/u';
    private const MAX_BULK = 200;
    private const MAX_TAGS = 8;

    public function __construct(
        private PDO $db,
        private HelpCategory $categories,
        private HelpArticle $articles,
        private HelpEngagement $engagement,
        private FileCache $cache
    ) {}

    public static function make(): self {
        $db = Database::connection();

        return new self($db, new HelpCategory($db), new HelpArticle($db), new HelpEngagement($db),
            new FileCache(STORAGE_PATH . '/cache'));
    }

    // =========================================================================
    // CATEGORIES
    // =========================================================================
    public function listCategories(): array {
        return ['success' => true, 'icons' => self::ICONS, 'items' => array_map(static fn (array $r): array => [
            'id' => (int) $r['id'], 'slug' => $r['slug'], 'name' => $r['name'], 'description' => $r['description'],
            'icon' => $r['icon'], 'is_published' => (bool) (int) $r['is_published'],
            'total_count' => (int) $r['total_count'], 'published_count' => (int) $r['published_count'],
        ], $this->categories->all())];
    }

    public function createCategory(array $in): array {
        [$f, $errors] = $this->categoryFields($in + ['is_published' => false], null);

        if ($errors) {
            return $this->invalid($errors);
        }

        $base = substr(BlogTitle::slugify($f['name']) ?: 'category', 0, 60);
        $slug = $base;

        for ($n = 2; $this->categories->slugExists($slug); $n++) {
            $slug = substr($base, 0, 55) . '-' . $n;
        }

        try {
            $id = $this->categories->create($slug, $f['name'], $f['description'], $f['icon'], $f['published'],
                $this->categories->nextSortOrder());
        } catch (\PDOException $e) {
            if ($this->isDuplicate($e)) {
                return $this->invalid(['name' => 'A category with this name already exists.']);
            }

            throw $e;
        }

        $this->invalidate();

        return ['success' => true, 'message' => 'Category created.', 'id' => $id, 'slug' => $slug];
    }

    public function updateCategory(int $id, array $in): array {
        $row = $this->categories->findById($id);

        if ($row === false) {
            return $this->fail('That category no longer exists.', 404);
        }

        [$f, $errors] = $this->categoryFields($in + ['name' => $row['name'], 'description' => $row['description'],
            'icon' => $row['icon'], 'is_published' => (bool) (int) $row['is_published']], $id);

        if ($errors) {
            return $this->invalid($errors);
        }

        try {
            $this->categories->update($id, $f['name'], $f['description'], $f['icon'], $f['published']);
        } catch (\PDOException $e) {
            if ($this->isDuplicate($e)) {
                return $this->invalid(['name' => 'A category with this name already exists.']);
            }

            throw $e;
        }

        $this->invalidate();

        return ['success' => true, 'message' => 'Category updated.'];
    }

    /** $ids must be exactly the current set of categories, in the desired order. */
    public function reorderCategories(mixed $ids): array {
        $ids = $this->ids($ids);
        $this->db->beginTransaction();

        try {
            $current = $this->categories->lockAllIds();

            if (count($ids) !== count($current) || array_diff($ids, $current) || array_diff($current, $ids)) {
                $this->db->rollBack();

                return $this->fail('The category list changed. Refresh and try again.', 409);
            }

            foreach ($ids as $index => $id) {
                $this->categories->setSortOrder($id, $index + 1);
            }

            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            throw $e;
        }

        $this->invalidate();

        return $this->listCategories();
    }

    /** Only empty categories can be deleted: move or delete the articles first. */
    public function deleteCategories(mixed $ids): array {
        $ids = $this->ids($ids);

        if (!$ids) {
            return $this->fail('No categories were selected.');
        }

        $this->db->beginTransaction();

        try {
            if (count($this->categories->lockByIds($ids)) !== count($ids)) {
                $this->db->rollBack();

                return $this->fail('One or more categories no longer exist. Refresh and try again.', 409);
            }

            if ($this->categories->articleCount($ids) > 0) {
                $this->db->rollBack();

                return $this->fail('A category that still has articles cannot be deleted. Move or delete its articles first.', 409);
            }

            $deleted = $this->categories->deleteMany($ids);
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            throw $e;
        }

        $this->invalidate();

        return ['success' => true, 'deleted' => $deleted, 'message' => 'Categories deleted.'];
    }

    // =========================================================================
    // ARTICLES
    // =========================================================================
    public function listArticles(array $q): array {
        $status = isset($q['status']) && in_array($q['status'], ['draft', 'published'], true) ? $q['status'] : null;
        $category = filter_var($q['category'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $search = isset($q['q']) && is_string($q['q']) ? mb_substr(trim($q['q']), 0, 100) : null;
        $page = max(1, min(1000, (int) ($q['page'] ?? 1)));
        $rows = $this->articles->adminList($category === false ? null : $category, $status, $search,
            ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE + 1);

        return ['success' => true, 'page' => $page, 'has_more' => count($rows) > self::PAGE_SIZE,
            'counts' => $this->articles->statusCounts(),
            'items' => array_map([$this, 'card'], array_slice($rows, 0, self::PAGE_SIZE))];
    }

    public function getArticle(int $id): array {
        return $this->present($id) ?? $this->fail('That article no longer exists.', 404);
    }

    public function createArticle(array $in, int $userId): array {
        [$changes, $errors, $tags] = $this->collect($in);

        if (!array_key_exists('title', $in)) {
            $errors['title'] = 'Add a title (at least 3 characters).';
        }

        if (!array_key_exists('category_id', $in) || empty($changes['category_id'])) {
            $errors['category_id'] ??= 'Choose a category.';
        }

        if ($errors) {
            return $this->invalid($errors);
        }

        $wanted = isset($in['slug']) && trim((string) $in['slug']) !== '' ? BlogTitle::slugify((string) $in['slug']) : '';
        $slug = $this->uniqueSlug($wanted !== '' ? $wanted : BlogTitle::slugify((string) $changes['title']), null);
        $data = $changes + ['description' => '', 'search_tags' => '', 'content_html' => '', 'content_text' => '',
            'read_seconds' => 0];
        $data += ['slug' => $slug, 'status' => 'draft', 'author_id' => $userId];

        if ($tags !== null) {
            $data['search_tags'] = $tags;
        }

        try {
            $id = $this->articles->insert($data);
        } catch (\PDOException $e) {
            if ($this->isDuplicate($e)) {
                return $this->invalid(['slug' => 'That address was just taken. Save again.']);
            }

            throw $e;
        }

        return $this->present($id) + ['message' => 'Draft saved.'];
    }

    /** Explicit Save. On a published article this updates the live version, so it must stay publishable. */
    public function saveArticle(int $id, array $in): array {
        [$changes, $errors, $tags] = $this->collect($in);
        $this->db->beginTransaction();

        try {
            $row = $this->articles->lockById($id);

            if ($row === false) {
                $this->db->rollBack();

                return $this->fail('That article no longer exists.', 404);
            }

            if ($tags !== null) {
                $changes['search_tags'] = $tags;
            }

            if (isset($in['slug']) && trim((string) $in['slug']) !== '') {
                $slug = BlogTitle::slugify((string) $in['slug']);

                if ($slug === '') {
                    $errors['slug'] = 'Use letters, numbers and hyphens.';
                } elseif ($slug !== $row['slug']) {
                    if ($row['first_published_at'] !== null) {
                        $errors['slug'] = 'The address is locked once an article has been published.';
                    } elseif ($this->articles->slugTaken(substr($slug, 0, 120), $id)) {
                        $errors['slug'] = 'That address is already used by another article.';
                    } else {
                        $changes['slug'] = substr($slug, 0, 120);
                    }
                }
            }

            if ($row['status'] === 'published') {
                $errors += $this->publishErrors(array_merge($row, $changes));
            }

            if ($errors) {
                $this->db->rollBack();

                return $this->invalid($errors);
            }

            $this->articles->update($id, $changes);
            $this->db->commit();
        } catch (\PDOException $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            if ($this->isDuplicate($e)) {
                return $this->invalid(['slug' => 'That address was just taken. Save again.']);
            }

            throw $e;
        }

        if ($row['status'] === 'published') {
            $this->invalidate();
        }

        return $this->present($id) + ['message' => 'Changes saved.'];
    }

    public function publish(int $id): array {
        $this->db->beginTransaction();

        try {
            $row = $this->articles->lockById($id);

            if ($row === false) {
                $this->db->rollBack();

                return $this->fail('That article no longer exists.', 404);
            }

            if ($row['status'] === 'published') {
                $this->db->rollBack();

                return $this->present($id);
            }

            $errors = $this->publishErrors($row);

            if ($errors) {
                $this->db->rollBack();

                return $this->invalid($errors);
            }

            $now = gmdate('Y-m-d H:i:s');
            $this->articles->update($id, ['status' => 'published', 'published_at' => $now,
                'first_published_at' => $row['first_published_at'] ?? $now]);
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            throw $e;
        }

        $this->invalidate();

        return $this->present($id) + ['message' => 'Article published.'];
    }

    /** Back to draft. The slug stays locked: it has been public. */
    public function unpublish(int $id): array {
        $this->db->beginTransaction();

        try {
            $row = $this->articles->lockById($id);

            if ($row === false || $row['status'] !== 'published') {
                $this->db->rollBack();

                return $this->fail('That article is not published.', 409);
            }

            $this->articles->update($id, ['status' => 'draft', 'published_at' => null]);
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            throw $e;
        }

        $this->invalidate();

        return $this->present($id) + ['message' => 'Moved back to drafts.'];
    }

    /** Irreversible. Feedback and reading rows go with the article (foreign keys). */
    public function deleteArticles(mixed $ids): array {
        $ids = $this->ids($ids);

        if (!$ids) {
            return $this->fail('No articles were selected.');
        }

        $this->db->beginTransaction();

        try {
            $found = $this->articles->lockByIds($ids);
            $deleted = $found ? $this->articles->deleteMany($found) : 0;
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            throw $e;
        }

        $this->invalidate();

        return ['success' => true, 'deleted' => $deleted, 'message' => 'Articles deleted.'];
    }

    /** What members would see for this content: the same sanitiser and decorator, nothing saved. */
    public function preview(array $in): array {
        $raw = (string) ($in['content_html'] ?? '');

        if (strlen($raw) > HelpHtml::MAX_BYTES) {
            return $this->invalid(['content_html' => 'The article is too long.']);
        }

        $r = HelpHtml::process($raw);

        return ['success' => true, 'html' => HelpHtml::decorate($r['html']), 'words' => $r['words']];
    }

    /** Read-only counts and comments for the editor. Comments are anonymous. */
    public function feedback(int $id): array {
        if ($this->articles->findById($id) === false) {
            return $this->fail('That article no longer exists.', 404);
        }

        return ['success' => true] + $this->engagement->summary($id) + ['comments' => array_map(
            static fn (array $r): array => ['comment' => $r['comment'], 'at' => self::iso($r['updated_at'])],
            $this->engagement->comments($id, 100))];
    }

    // =========================================================================
    // VALIDATION
    // =========================================================================
    /** @return array{0:array,1:array,2:?string} [changes, errors, tags string] (only keys present in $in are read) */
    private function collect(array $in): array {
        $c = [];
        $e = [];
        $tags = null;

        if (array_key_exists('title', $in)) {
            $v = $this->clean($in['title']);

            if (mb_strlen($v) < 3 || mb_strlen($v) > 160) {
                $e['title'] = 'The title must be between 3 and 160 characters.';
            } elseif (preg_match('/[<>]/', $v)) {
                $e['title'] = 'Titles cannot contain < or >.';
            } else {
                $c['title'] = $v;
            }
        }

        if (array_key_exists('description', $in)) {
            $v = $this->clean($in['description']);

            if (mb_strlen($v) > 240) {
                $e['description'] = 'The description must not exceed 240 characters.';
            } else {
                $c['description'] = $v;
            }
        }

        if (array_key_exists('category_id', $in)) {
            $id = filter_var($in['category_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

            if ($id === false || $this->categories->findById($id) === false) {
                $e['category_id'] = 'Choose a category.';
            } else {
                $c['category_id'] = $id;
            }
        }

        if (array_key_exists('tags', $in)) {
            [$tags, $error] = $this->normalizeTags($in['tags']);

            if ($error !== null) {
                $e['tags'] = $error;
            }
        }

        if (array_key_exists('content_html', $in)) {
            $raw = (string) $in['content_html'];

            if (strlen($raw) > HelpHtml::MAX_BYTES) {
                $e['content_html'] = 'The article is too long.';
            } else {
                $r = HelpHtml::process($raw);
                $c['content_html'] = $r['html'];
                $c['content_text'] = $r['text'];
                $c['read_seconds'] = $r['read_seconds']; // internal, system-managed
            }
        }

        return [$c, $e, $tags];
    }

    private function publishErrors(array $r): array {
        $e = [];

        if (mb_strlen(trim((string) $r['title'])) < 3) {
            $e['title'] = 'Add a title (at least 3 characters).';
        }

        if (mb_strlen(trim((string) $r['description'])) < 10) {
            $e['description'] = 'Add a description (at least 10 characters).';
        }

        if (empty($r['category_id']) || $this->categories->findById((int) $r['category_id']) === false) {
            $e['category_id'] = 'Choose a category.';
        }

        if (trim((string) $r['content_text']) === '') {
            $e['content_html'] = 'Write some content first.';
        }

        return $e;
    }

    /** @return array{0:?string,1:?string} tags joined as "a, b" for the FULLTEXT index, or an error */
    private function normalizeTags(mixed $raw): array {
        if (!is_array($raw)) {
            return [null, 'Tags must be a list.'];
        }

        $out = [];
        $seen = [];

        foreach ($raw as $tag) {
            $name = $this->clean(is_scalar($tag) ? $tag : '');

            if ($name === '') {
                continue;
            }

            if (mb_strlen($name) < 2 || mb_strlen($name) > 30 || !preg_match(self::TAG_PATTERN, $name)) {
                return [null, 'Tags are 2 to 30 characters: letters, numbers, spaces and & + # . -'];
            }

            if (!isset($seen[mb_strtolower($name)])) {
                $seen[mb_strtolower($name)] = true;
                $out[] = $name;
            }
        }

        return count($out) > self::MAX_TAGS ? [null, 'Use at most ' . self::MAX_TAGS . ' tags.'] : [implode(', ', $out), null];
    }

    private function categoryFields(array $in, ?int $ignoreId): array {
        $name = $this->clean($in['name'] ?? '');
        $description = $this->clean($in['description'] ?? '');
        $icon = (string) ($in['icon'] ?? 'fa-circle-question');
        $e = [];

        if (mb_strlen($name) < 2 || mb_strlen($name) > 40) {
            $e['name'] = 'Name must be between 2 and 40 characters.';
        } elseif (!preg_match(self::NAME_PATTERN, $name)) {
            $e['name'] = 'Use letters, numbers, spaces and basic punctuation only.';
        } else {
            $found = $this->categories->findByName($name);

            if ($found !== false && (int) $found['id'] !== $ignoreId) {
                $e['name'] = 'A category with this name already exists.';
            }
        }

        if (mb_strlen($description) > 240) {
            $e['description'] = 'Description must not exceed 240 characters.';
        }

        if (!in_array($icon, self::ICONS, true)) {
            $e['icon'] = 'Choose one of the listed icons.';
        }

        return [['name' => $name, 'description' => $description, 'icon' => $icon,
            'published' => filter_var($in['is_published'] ?? false, FILTER_VALIDATE_BOOLEAN)], $e];
    }

    // =========================================================================
    // HELPERS
    // =========================================================================
    private function uniqueSlug(string $base, ?int $ignoreId): string {
        $base = substr($base, 0, 120) ?: 'article';
        $slug = $base;

        for ($n = 2; $this->articles->slugTaken($slug, $ignoreId); $n++) {
            $slug = substr($base, 0, 110) . '-' . $n;

            if ($n > 60) {
                return substr($base, 0, 100) . '-' . bin2hex(random_bytes(3));
            }
        }

        return $slug;
    }

    private function present(int $id): ?array {
        $r = $this->articles->findById($id);

        if ($r === false) {
            return null;
        }

        return ['success' => true, 'article' => [
            'id' => (int) $r['id'], 'slug' => $r['slug'], 'slug_locked' => $r['first_published_at'] !== null,
            'title' => $r['title'], 'description' => $r['description'],
            'category_id' => (int) $r['category_id'], 'category' => $r['category_name'],
            'tags' => $r['search_tags'] === '' ? [] : explode(', ', $r['search_tags']),
            'content_html' => $r['content_html'], 'status' => $r['status'],
            'published_at' => self::iso($r['published_at']), 'updated_at' => self::iso($r['updated_at']),
        ]];
    }

    private function card(array $r): array {
        return ['id' => (int) $r['id'], 'slug' => $r['slug'], 'title' => $r['title'], 'status' => $r['status'],
            'category_id' => (int) $r['category_id'], 'category' => $r['category_name'],
            'published_at' => self::iso($r['published_at']), 'updated_at' => self::iso($r['updated_at'])];
    }

    /** Drops every Help cache (content and Popular). Never throws. */
    private function invalidate(): void {
        foreach ([HelpService::NS_CONTENT, HelpService::NS_POPULAR] as $namespace) {
            try {
                $this->cache->invalidate($namespace);
            } catch (\Throwable $e) {
                Logger::error($e);
            }
        }
    }

    private function clean(mixed $value): string {
        return trim((string) preg_replace('/\s+/u', ' ', (string) $value));
    }

    /** @return int[] */
    private function ids(mixed $ids): array {
        if (!is_array($ids)) {
            return [];
        }

        $clean = [];

        foreach ($ids as $id) {
            if ((is_int($id) || (is_string($id) && ctype_digit($id))) && (int) $id > 0) {
                $clean[(int) $id] = (int) $id;
            }
        }

        return array_slice(array_values($clean), 0, self::MAX_BULK);
    }

    private function isDuplicate(\PDOException $e): bool {
        return ($e->errorInfo[0] ?? '') === '23000' && (int) ($e->errorInfo[1] ?? 0) === 1062;
    }

    private static function iso(?string $utc): ?string {
        return $utc === null ? null : (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
    }

    private function invalid(array $errors): array {
        return ['success' => false, 'status' => 422, 'errors' => $errors];
    }

    private function fail(string $message, int $status = 422): array {
        return ['success' => false, 'status' => $status, 'message' => $message];
    }
}