<?php
namespace App\Models;
use PDO;

class HelpArticle {
    /** The one definition of "visible to members": a published article in a published category. */
    private const PUBLIC = "a.status = 'published' AND c.is_published = 1";
    private const JOIN = " FROM help_articles a INNER JOIN help_categories c ON c.id = a.category_id";
    private const WRITABLE = ['category_id', 'slug', 'title', 'description', 'search_tags', 'content_html',
        'content_text', 'read_seconds', 'status', 'first_published_at', 'published_at', 'author_id'];

    public function __construct(private PDO $db) {}

    // ---- member reads (never selects read_seconds except publicRef, which stays server-side) -------------
    public function publicBySlug(string $slug): array|false {
        $stmt = $this->db->prepare("SELECT a.slug, a.title, a.description, a.content_html, c.slug AS category_slug,
            c.name AS category_name" . self::JOIN . " WHERE a.slug = :slug AND " . self::PUBLIC . " LIMIT 1");
        $stmt->execute([':slug' => $slug]);

        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    /** @return array{id:int|string,read_seconds:int|string}|false for feedback and the reading heartbeat only */
    public function publicRef(string $slug): array|false {
        $stmt = $this->db->prepare("SELECT a.id, a.read_seconds" . self::JOIN
            . " WHERE a.slug = :slug AND " . self::PUBLIC . " LIMIT 1");
        $stmt->execute([':slug' => $slug]);

        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function publicByCategory(int $categoryId): array {
        $stmt = $this->db->prepare("SELECT a.slug, a.title, a.description" . self::JOIN
            . " WHERE a.category_id = :cat AND " . self::PUBLIC . " ORDER BY a.title ASC, a.id ASC");
        $stmt->execute([':cat' => $categoryId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function popular(int $minReaders, int $limit, string $since): array {
        $stmt = $this->db->prepare("SELECT a.slug, a.title, c.slug AS category_slug, c.name AS category_name,
                COUNT(DISTINCT r.user_id) AS readers" . self::JOIN . "
            INNER JOIN help_article_reads r ON r.article_id = a.id AND r.qualified = 1 AND r.read_date >= :since
            WHERE " . self::PUBLIC . " GROUP BY a.id, c.id HAVING readers >= " . (int) $minReaders . "
            ORDER BY readers DESC, a.title ASC LIMIT " . (int) $limit);
        $stmt->execute([':since' => $since]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * FULLTEXT, boolean mode, prefix matching. Every word must appear in the same field. Weights keep the
     * agreed order: title > description > tags/category > body. Every parameter name is unique because the
     * connection uses native prepared statements.
     *
     * @param list<string> $tokens letters/digits only, at least 3 characters, no stopwords
     */
    public function searchFulltext(array $tokens, int $limit): array {
        $params = [];
        $n = 0;
        $bind = static function (mixed $value) use (&$params, &$n): string {
            $name = ':p' . (++$n);
            $params[$name] = $value;

            return $name;
        };
        $boolean = implode(' ', array_map(static fn (string $t): string => '+' . $t . '*', $tokens));
        $match = static fn (string $col): string => "MATCH($col) AGAINST (" . $bind($boolean) . ' IN BOOLEAN MODE)';
        $category = static fn (): string => '(' . implode(' AND ', array_map(
            static fn (string $t): string => 'c.name LIKE ' . $bind(self::like($t)) . " ESCAPE '!'", $tokens)) . ')';

        $score = '(' . $match('a.title') . ' * 8 + ' . $match('a.description') . ' * 4 + '
            . $match('a.search_tags') . ' * 2 + ' . $match('a.content_text') . ' + IF(' . $category() . ', 2, 0))';
        $where = '(' . implode(' OR ', [$match('a.title'), $match('a.description'), $match('a.search_tags'),
            $match('a.content_text'), $category()]) . ')';

        $stmt = $this->db->prepare("SELECT a.slug, a.title, c.slug AS category_slug, c.name AS category_name,
            $score AS score" . self::JOIN . " WHERE " . self::PUBLIC . " AND $where
            ORDER BY score DESC, a.title ASC LIMIT " . (int) $limit);
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** For terms under three characters (below the FULLTEXT minimum token size): title, description, tags, category. */
    public function searchLike(array $tokens, int $limit): array {
        $params = [];
        $n = 0;
        $like = static function (string $col, string $token) use (&$params, &$n): string {
            $name = ':p' . (++$n);
            $params[$name] = self::like($token);

            return "$col LIKE $name ESCAPE '!'";
        };
        $where = [];
        $score = [];

        foreach ($tokens as $t) {
            $where[] = '(' . implode(' OR ', [$like('a.title', $t), $like('a.description', $t),
                $like('a.search_tags', $t), $like('c.name', $t)]) . ')';
            $score[] = 'IF(' . $like('a.title', $t) . ', 8, 0) + IF(' . $like('a.description', $t) . ', 4, 0)'
                . ' + IF(' . $like('a.search_tags', $t) . ', 2, 0) + IF(' . $like('c.name', $t) . ', 2, 0)';
        }

        $stmt = $this->db->prepare("SELECT a.slug, a.title, c.slug AS category_slug, c.name AS category_name,
            (" . implode(' + ', $score) . ") AS score" . self::JOIN . " WHERE " . self::PUBLIC
            . ' AND ' . implode(' AND ', $where) . " ORDER BY score DESC, a.title ASC LIMIT " . (int) $limit);
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // ---- admin ---------------------------------------------------------------------------------------------
    public function adminList(?int $categoryId, ?string $status, ?string $search, int $offset, int $limit): array {
        $params = [];
        $where = '1 = 1';

        if ($categoryId !== null) {
            $where .= ' AND a.category_id = :cat';
            $params[':cat'] = $categoryId;
        }

        if ($status !== null) {
            $where .= ' AND a.status = :status';
            $params[':status'] = $status;
        }

        if ($search !== null && $search !== '') {
            $where .= " AND (a.title LIKE :q1 ESCAPE '!' OR a.slug LIKE :q2 ESCAPE '!' OR a.description LIKE :q3 ESCAPE '!')";
            $like = self::like($search);

            foreach ([':q1', ':q2', ':q3'] as $name) {
                $params[$name] = $like;
            }
        }

        $stmt = $this->db->prepare("SELECT a.id, a.slug, a.title, a.description, a.status, a.category_id,
            a.first_published_at, a.published_at, a.updated_at, c.name AS category_name" . self::JOIN . "
            WHERE $where ORDER BY a.updated_at DESC, a.id DESC LIMIT :limit OFFSET :offset");

        foreach ($params as $name => $value) {
            $stmt->bindValue($name, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }

        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string,int> */
    public function statusCounts(): array {
        $counts = ['draft' => 0, 'published' => 0];

        foreach ($this->db->query("SELECT status, COUNT(*) AS n FROM help_articles GROUP BY status") as $row) {
            $counts[$row['status']] = (int) $row['n'];
        }

        return $counts;
    }

    public function findById(int $id): array|false {
        $stmt = $this->db->prepare("SELECT a.*, c.name AS category_name" . self::JOIN . " WHERE a.id = :id LIMIT 1");
        $stmt->execute([':id' => $id]);

        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function lockById(int $id): array|false {
        $stmt = $this->db->prepare("SELECT * FROM help_articles WHERE id = :id LIMIT 1 FOR UPDATE");
        $stmt->execute([':id' => $id]);

        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    /** @param int[] $ids */
    public function lockByIds(array $ids): array {
        $stmt = $this->db->prepare("SELECT id FROM help_articles
            WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ") FOR UPDATE");
        $stmt->execute(array_values($ids));

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    public function slugTaken(string $slug, ?int $ignoreId): bool {
        $stmt = $this->db->prepare("SELECT id FROM help_articles WHERE slug = :slug LIMIT 1");
        $stmt->execute([':slug' => $slug]);
        $found = $stmt->fetchColumn();

        return $found !== false && (int) $found !== $ignoreId;
    }

    public function insert(array $data): int {
        $cols = array_values(array_intersect(self::WRITABLE, array_keys($data)));
        $stmt = $this->db->prepare('INSERT INTO help_articles (' . implode(',', $cols) . ') VALUES ('
            . implode(',', array_map(static fn (string $c): string => ':' . $c, $cols)) . ')');

        foreach ($cols as $c) {
            $stmt->bindValue(':' . $c, $data[$c], self::type($data[$c]));
        }

        $stmt->execute();

        return (int) $this->db->lastInsertId();
    }

    public function update(int $id, array $data): void {
        $cols = array_values(array_intersect(self::WRITABLE, array_keys($data)));

        if (!$cols) {
            return;
        }

        $stmt = $this->db->prepare('UPDATE help_articles SET ' . implode(',', array_map(
            static fn (string $c): string => "$c = :$c", $cols)) . ' WHERE id = :__id');

        foreach ($cols as $c) {
            $stmt->bindValue(':' . $c, $data[$c], self::type($data[$c]));
        }

        $stmt->bindValue(':__id', $id, PDO::PARAM_INT);
        $stmt->execute();
    }

    /** @param int[] $ids */
    public function deleteMany(array $ids): int {
        $stmt = $this->db->prepare('DELETE FROM help_articles
            WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute(array_values($ids));

        return $stmt->rowCount();
    }

    private static function like(string $s): string {
        return '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $s) . '%';
    }

    private static function type(mixed $v): int {
        return $v === null ? PDO::PARAM_NULL : (is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
}