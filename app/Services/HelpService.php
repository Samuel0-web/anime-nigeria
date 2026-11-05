<?php
namespace App\Services;

use App\Core\Logger;
use App\Database\Database;
use App\Models\HelpArticle;
use App\Models\HelpCategory;
use App\Models\HelpEngagement;
use App\Support\FileCache;
use App\Support\HelpHtml;

/**
 * Everything a member can read in the Help Centre. Visibility (published article AND published category) is
 * decided in the models' SQL, and misses are never cached, so an unpublished or hidden article is unreachable
 * through every method here. Cached payloads hold nothing per-member.
 */
final class HelpService {
    public const NS_CONTENT = 'help-content';
    public const NS_POPULAR = 'help-popular';
    public const MAX_RESULTS = 8;
    public const POPULAR_LIMIT = 5;
    public const POPULAR_MIN_READERS = 2;
    public const POPULAR_DAYS = 30;
    public const MAX_COMMENT = 1000;

    private const TTL_CONTENT = 3600;
    private const TTL_POPULAR = 300;
    private const READ_RATIO = 0.4;
    private const READ_FLOOR = 10;
    private const TRIM_DAYS = 90;
    /** InnoDB's default stopwords: required terms from this list would match nothing. */
    private const STOP = ['a', 'about', 'an', 'are', 'as', 'at', 'be', 'by', 'com', 'de', 'en', 'for', 'from',
        'how', 'i', 'in', 'is', 'it', 'la', 'of', 'on', 'or', 'that', 'the', 'this', 'to', 'was', 'what',
        'when', 'where', 'who', 'will', 'with', 'und', 'www'];

    public function __construct(
        private HelpCategory $categories,
        private HelpArticle $articles,
        private HelpEngagement $engagement,
        private FileCache $cache
    ) {}

    public static function make(): self {
        $db = Database::connection();

        return new self(new HelpCategory($db), new HelpArticle($db), new HelpEngagement($db),
            new FileCache(STORAGE_PATH . '/cache'));
    }

    // ---- reads -----------------------------------------------------------------------------------------------
    public function categories(): array {
        return $this->cache->remember(self::NS_CONTENT, 'categories', self::TTL_CONTENT,
            fn (): array => array_map(static fn (array $r): array => [
                'slug' => $r['slug'], 'name' => $r['name'], 'description' => $r['description'],
                'icon' => $r['icon'], 'count' => (int) $r['article_count'],
            ], $this->categories->publicAll()));
    }

    public function category(string $slug): ?array {
        if (!self::validSlug($slug, 60)) {
            return null;
        }

        return $this->cache->remember(self::NS_CONTENT, 'category:' . $slug, self::TTL_CONTENT,
            function () use ($slug): ?array {
                $category = $this->categories->publicBySlug($slug);

                if ($category === false) {
                    return null;
                }

                return [
                    'category' => ['slug' => $category['slug'], 'name' => $category['name'],
                        'description' => $category['description']],
                    'articles' => array_map(static fn (array $r): array => [
                        'slug' => $r['slug'], 'title' => $r['title'], 'description' => $r['description'],
                    ], $this->articles->publicByCategory((int) $category['id'])),
                ];
            }, static fn (mixed $v): bool => $v !== null);
    }

    public function article(string $slug): ?array {
        if (!self::validSlug($slug, 120)) {
            return null;
        }

        return $this->cache->remember(self::NS_CONTENT, 'article:' . $slug, self::TTL_CONTENT,
            function () use ($slug): ?array {
                $row = $this->articles->publicBySlug($slug);

                return $row === false ? null : [
                    'slug' => $row['slug'], 'title' => $row['title'], 'description' => $row['description'],
                    'category' => ['slug' => $row['category_slug'], 'name' => $row['category_name']],
                    'content_html' => HelpHtml::decorate((string) $row['content_html']),
                ];
            }, static fn (mixed $v): bool => $v !== null);
    }

    public function popular(?int $now = null): array {
        $since = gmdate('Y-m-d', ($now ?? time()) - self::POPULAR_DAYS * 86400);

        return $this->cache->remember(self::NS_POPULAR, 'list', self::TTL_POPULAR,
            fn (): array => array_map([self::class, 'card'],
                $this->articles->popular(self::POPULAR_MIN_READERS, self::POPULAR_LIMIT, $since)));
    }

    /** Never cached: arbitrary search strings must not create cache files. */
    public function search(string $query): array {
        $query = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $query)), 0, 100);

        if (mb_strlen($query) < 2) {
            return ['success' => true, 'items' => []];
        }

        preg_match_all('/[\p{L}\p{N}]+/u', mb_strtolower($query), $m);
        $words = array_slice(array_values(array_unique($m[0])), 0, 6);

        if (!$words) {
            return ['success' => true, 'items' => []];
        }

        // Short words ("do", "my") and stopwords ("how", "the") are dropped from full-text matching. Only a
        // query with no usable term at all (for example "ui" or "how to") falls back to LIKE.
        $terms = array_values(array_filter($words,
            static fn (string $w): bool => mb_strlen($w) >= 3 && !in_array($w, self::STOP, true)));
        $rows = $terms ? $this->articles->searchFulltext($terms, self::MAX_RESULTS)
            : $this->articles->searchLike($words, self::MAX_RESULTS);

        return ['success' => true, 'items' => array_map([self::class, 'card'], $rows)];
    }

    /** This member's own vote on an article, or null. */
    public function myFeedback(int $userId, string $slug): ?array {
        $ref = $this->ref($slug);
        $row = $ref === null ? false : $this->engagement->feedbackFor($ref['id'], $userId);

        return $row === false ? null : ['helpful' => (bool) (int) $row['helpful'], 'comment' => $row['comment']];
    }

    // ---- writes (members only; the endpoint enforces the role) -----------------------------------------------
    public function feedback(int $userId, string $slug, mixed $helpful, mixed $comment): array {
        $ref = $this->ref($slug);

        if ($ref === null) {
            return $this->fail('This article is not available.', 404);
        }

        if (!is_bool($helpful)) {
            return $this->invalid(['helpful' => 'Choose Yes or No.']);
        }

        $text = null;

        if (!$helpful && $comment !== null && $comment !== '') {
            if (!is_string($comment)) {
                return $this->invalid(['comment' => 'Enter your comment as text.']);
            }

            $text = self::cleanComment($comment);

            if (mb_strlen($text) > self::MAX_COMMENT) {
                return $this->invalid(['comment' => 'Comments are limited to 1,000 characters.']);
            }

            $text = $text === '' ? null : $text;
        }

        $this->engagement->setFeedback($ref['id'], $userId, $helpful, $text);

        return ['success' => true, 'feedback' => ['helpful' => $helpful, 'comment' => $text]];
    }

    /** The open article panel calls this every ~10 s while the tab is visible. The answer never says why or how much. */
    public function heartbeat(int $userId, string $slug, ?int $now = null): array {
        $ref = $this->ref($slug);

        if ($ref === null) {
            return $this->fail('This article is not available.', 404);
        }

        $now ??= time();
        $this->engagement->beat($ref['id'], $userId, gmdate('Y-m-d H:i:s', $now), self::threshold($ref['read_seconds']));

        try { // opportunistic trim, at most once an hour
            $this->cache->remember('help-maintenance', 'trim', 3600, fn (): int => $this->engagement
                ->trim(gmdate('Y-m-d', $now - self::TRIM_DAYS * 86400)));
        } catch (\Throwable $e) {
            Logger::error($e);
        }

        return ['success' => true];
    }

    // ---- helpers ---------------------------------------------------------------------------------------------
    /** 40% of the estimated reading time, never below 10 seconds. Internal: nothing sends this to the browser. */
    private static function threshold(int $readSeconds): int {
        return max(self::READ_FLOOR, (int) ceil($readSeconds * self::READ_RATIO));
    }

    /** @return array{id:int,read_seconds:int}|null */
    private function ref(string $slug): ?array {
        if (!self::validSlug($slug, 120)) {
            return null;
        }

        $row = $this->articles->publicRef($slug);

        return $row === false ? null : ['id' => (int) $row['id'], 'read_seconds' => (int) $row['read_seconds']];
    }

    private static function card(array $r): array {
        return ['slug' => $r['slug'], 'title' => $r['title'],
            'category' => ['slug' => $r['category_slug'], 'name' => $r['category_name']]];
    }

    private static function validSlug(string $slug, int $max): bool {
        return strlen($slug) <= $max && preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) === 1;
    }

    private static function cleanComment(string $s): string {
        $s = str_replace(["\r\n", "\r"], "\n", mb_scrub($s));
        $s = preg_replace('/[\x00-\x09\x0B\x0C\x0E-\x1F\x7F]/', '', $s) ?? '';
        $s = preg_replace('/[ \t]+/', ' ', $s) ?? '';
        $s = preg_replace('/\n{3,}/', "\n\n", $s) ?? '';

        return trim($s);
    }

    private function invalid(array $errors): array {
        return ['success' => false, 'status' => 422, 'errors' => $errors];
    }

    private function fail(string $message, int $status = 422): array {
        return ['success' => false, 'status' => $status, 'message' => $message];
    }
}