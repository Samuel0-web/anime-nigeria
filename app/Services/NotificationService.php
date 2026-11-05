<?php
namespace App\Services;

use App\Core\Logger;
use App\Database\Database;
use App\Models\Notification;
use App\Models\UserPreference;
use App\Support\FileCache;
use App\Support\RelativeTime;

/**
 * The single entry point for notifications.
 *
 * WRITE (static, safe to call from anywhere):
 *   NotificationService::send(userId: 12, type: 'achievement', title: '...');
 *   NotificationService::sendToRole(['admin', 'moderator'], 'blog', '...');
 *
 * Both persist, invalidate the recipient's cache, and return. The SSE stream
 * polls the notifications table, so a successful insert is delivered with no
 * extra publish step. A notification failure is logged and never breaks the
 * feature that triggered it (send() returns null, sendToRole() returns 0).
 *
 * READ (instance, via NotificationService::make()): used by the member and
 * admin pages, APIs, header and SSE.
 */
final class NotificationService {
    public const PAGE_SIZE = 20;
    /** Seconds an unread achievement notification stays eligible for the unlock banner. */
    public const BANNER_WINDOW = 120;

    private const CACHE_TTL = 60;
    private const MAX_BULK = 100;
    private const ACCENTS = ['gold', 'teal', 'violet', 'ember', 'crimson'];

    private static ?self $instance = null;
    private static ?array $types = null;

    private ?UserPreference $preferences = null;

    public function __construct(private Notification $notifications, private FileCache $cache) {}

    public static function make(): self {
        return self::$instance ??= new self(
            new Notification(Database::connection()),
            new FileCache(STORAGE_PATH . '/cache')
        );
    }

    // =========================================================================
    // Type registry
    // =========================================================================
    /** @return array<string, array{label:string,audience:string,icon:string,accent:string,roles:string[]}> */
    public static function types(): array {
        return self::$types ??= require ROOT_PATH . '/config/notification_types.php';
    }

    /** Types shown in one UI ('member' or 'admin'). */
    public static function typesFor(string $audience): array {
        return array_filter(self::types(), static fn (array $t): bool => $t['audience'] === $audience);
    }

    // =========================================================================
    // Write API
    // =========================================================================
    /** Notify one user. Returns the new notification id, or null if it was not sent. */
    public static function send(int $userId, string $type, string $title, ?string $description = null,
        ?string $url = null, ?string $ctaLabel = null, ?string $icon = null, ?string $accent = null,
        ?string $meta = null
    ): ?int {
        try {
            $service = self::make();
            $row = $service->build($type, $title, $description, $url, $ctaLabel, $icon, $accent, $meta);
            $role = $service->notifications->roleOf($userId);

            if ($role === null || !in_array($role, self::types()[$type]['roles'], true)) {
                throw new \InvalidArgumentException(
                    "User {$userId} cannot receive '{$type}' notifications."
                );
            }

            // Optional notifications respect the recipient's preference. Mandatory types never do.
            if (!$service->allowed($userId, $type)) {
                return null;
            }

            $id = $service->notifications->create($userId, $row);
            $service->forget($userId);
            return $id;
        } catch (\Throwable $e) {
            Logger::error($e);
            return null;
        }
    }

    /**
     * Notify everyone in the given role(s). Recipients are resolved NOW and each
     * gets their own row, so read state, deletion, counts, cache and SSE are all
     * independent. Roles the type does not allow are dropped (a moderator never
     * receives a type that lists only 'admin'). Returns the number of recipients.
     *
     * @param string|string[] $roles
     * @param int[]           $exceptUserIds e.g. the admin who triggered the event
     */
    public static function sendToRole(string|array $roles, string $type, string $title,
        ?string $description = null, ?string $url = null, ?string $ctaLabel = null,
        ?string $icon = null, ?string $accent = null, array $exceptUserIds = []
    ): int {
        try {
            $service = self::make();
            $row = $service->build($type, $title, $description, $url, $ctaLabel, $icon, $accent);
            $allowed = array_values(array_intersect((array) $roles, self::types()[$type]['roles']));
            $except = array_values(array_unique(array_filter(array_map('intval', $exceptUserIds))));
            $recipients = array_values(array_unique($service->notifications->recipientIds($allowed, $except)));

            if (!self::isMandatory($type)) {
                $optedOut = $service->preferences()->notificationsDisabledAmong($recipients);
                $recipients = array_values(array_diff($recipients, $optedOut));
            }

            if (!$recipients) {
                return 0;
            }

            $service->notifications->createMany($recipients, $row);

            foreach ($recipients as $recipientId) {
                $service->forget($recipientId);
            }

            return count($recipients);
        } catch (\Throwable $e) {
            Logger::error($e);
            return 0;
        }
    }

    // =========================================================================
    // Read API (always scoped to $userId)
    // =========================================================================
    /** Cached. For header badges and the dashboard. */
    public function unreadCount(int $userId): int {
        return (int) $this->cache->remember(self::namespace($userId), 'count', self::CACHE_TTL,
            fn () => $this->notifications->unreadCount($userId)
        );
    }

    /** Uncached. For the SSE stream, which must never see stale data. */
    public function unreadCountLive(int $userId): int {
        return $this->notifications->unreadCount($userId);
    }

    /** Cached latest rows for the header dropdown and the dashboard, presented for the UI. */
    public function recent(int $userId, int $limit = 4): array {
        $limit = max(1, min(10, $limit));

        // Raw rows are cached; relative time is computed on every read.
        $rows = $this->cache->remember(self::namespace($userId), 'recent:' . $limit, self::CACHE_TTL,
            fn () => $this->notifications->page($userId, null, null, null, $limit)
        );

        return array_map([$this, 'present'], $rows);
    }

    /**
     * Full-page open. Order matters for race safety:
     *   1. capture the boundary (max id right now)
     *   2. read the page capped at that boundary (rows still show as unread)
     *   3. mark only id <= boundary as read
     * A notification created after step 1 has a higher id: it is not in the
     * page, not marked read, and the SSE stream starts from `boundary`.
     */
    public function openPage(int $userId, int $limit = self::PAGE_SIZE): array {
        $boundary = $this->notifications->maxId($userId);
        $rows = $boundary > 0
            ? $this->notifications->page($userId, null, null, $boundary, $limit + 1)
            : [];

        if ($boundary > 0 && $this->notifications->markReadUpTo($userId, $boundary) > 0) {
            $this->forget($userId);
        }

        return $this->batch($rows, $limit) + ['boundary' => $boundary];
    }

    /** Cursor page for "Load more" and filters. Never marks anything read. */
    public function page(int $userId, ?string $typeKey, ?int $cursor, string $audience,
        int $limit = self::PAGE_SIZE
    ): array {
        $types = null;

        if ($typeKey !== null) {
            if (!isset(self::typesFor($audience)[$typeKey])) {
                throw new \InvalidArgumentException('Unknown notification type.');
            }

            $types = [$typeKey];
        }

        $limit = max(1, min(50, $limit));

        return $this->batch($this->notifications->page($userId, $types, $cursor, null, $limit + 1), $limit);
    }

    /** New rows after $afterId, oldest first, presented. For the SSE stream. */
    public function since(int $userId, int $afterId, int $limit = 20): array {
        return array_map([$this, 'present'], $this->notifications->after($userId, $afterId, $limit));
    }

    /** Unread achievement notifications from the last BANNER_WINDOW seconds, for the unlock banner. Raw rows. */
    public function bannerCandidates(int $userId, int $afterId, int $limit = 5): array {
        return $this->notifications->bannerCandidates($userId, $afterId, self::BANNER_WINDOW, max(1, min(10, $limit)));
    }

    public function delete(int $userId, int $id): bool {
        return $this->deleteMany($userId, [$id]) === 1;
    }

    /** Returns how many rows were actually deleted. Foreign or stale ids are ignored. */
    public function deleteMany(int $userId, array $ids): int {
        $clean = [];

        foreach ($ids as $id) {
            if ((is_int($id) || (is_string($id) && ctype_digit($id))) && (int) $id > 0) {
                $clean[(int) $id] = (int) $id;
            }
        }

        $clean = array_slice(array_values($clean), 0, self::MAX_BULK);
        $deleted = $this->notifications->deleteOwned($userId, $clean);

        if ($deleted > 0) {
            $this->forget($userId);
        }

        return $deleted;
    }

    public static function parseCursor(?string $cursor): ?int {
        return $cursor !== null && ctype_digit($cursor) && (int) $cursor > 0 ? (int) $cursor : null;
    }

    // =========================================================================
    // Presentation: persisted row -> the shape the existing partials expect
    // =========================================================================
    public function present(array $row): array {
        $ts = (int) $row['created_ts'];
        $item = [
            'id'          => (string) (int) $row['id'],
            'type'        => (string) $row['type'],
            'category'    => self::types()[$row['type']]['label'] ?? 'Notification',
            'accent'      => (string) $row['accent'],
            'icon'        => (string) $row['icon'],
            'title'       => (string) $row['title'],
            'description' => (string) ($row['description'] ?? ''),
            'time'        => RelativeTime::ago($ts),
            'ts'          => $ts,
            'unread'      => $row['read_at'] === null,
        ];

        if (!empty($row['url']) && !empty($row['cta_label'])) {
            $item['cta'] = ['label' => (string) $row['cta_label'], 'url' => (string) $row['url']];
        }

        return $item;
    }

    // =========================================================================
    // Internals
    // =========================================================================
    private function batch(array $rows, int $limit): array {
        $hasMore = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $items = array_map([$this, 'present'], $rows);

        return [
            'items'       => $items,
            'has_more'    => $hasMore,
            'next_cursor' => $hasMore && $items ? end($items)['id'] : null,
        ];
    }

    /** Validates and normalizes one notification. Throws on programmer error. */
    private function build(string $type, string $title, ?string $description, ?string $url,
        ?string $ctaLabel, ?string $icon, ?string $accent, ?string $meta = null
    ): array {
        $typeConfig = self::types()[$type] ?? null;

        if ($typeConfig === null) {
            throw new \InvalidArgumentException("Unknown notification type '{$type}'.");
        }

        $title = self::clean($title, 120);

        if ($title === '') {
            throw new \InvalidArgumentException('Notification title is required.');
        }

        $description = $description === null ? null : self::clean($description, 255);
        $icon = $icon ?? $typeConfig['icon'];
        $accent = $accent ?? $typeConfig['accent'];

        if (!preg_match('/^fa-[a-z0-9-]{1,36}$/', $icon)) {
            throw new \InvalidArgumentException('Invalid notification icon.');
        }

        if (!in_array($accent, self::ACCENTS, true)) {
            throw new \InvalidArgumentException('Invalid notification accent.');
        }

        $url = $url === null || trim($url) === '' ? null : trim($url);

        if ($url !== null && !self::validUrl($url)) {
            throw new \InvalidArgumentException('Invalid notification URL.');
        }

        // A button needs both parts: no URL means no CTA; a URL with no label gets "View".
        $ctaLabel = $url === null ? null : (self::clean((string) $ctaLabel, 40) ?: 'View');
        $meta = $meta === null ? null : trim($meta);
        $meta = $meta === '' ? null : $meta;

        if ($meta !== null && !preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $meta)) {
            throw new \InvalidArgumentException('Invalid notification meta.');
        }

        return [
            'type'        => $type,
            'title'       => $title,
            'description' => $description === '' ? null : $description,
            'icon'        => $icon,
            'accent'      => $accent,
            'url'         => $url,
            'cta_label'   => $ctaLabel,
            'meta'        => $meta,
        ];
    }

    /** Plain text only: control chars stripped, whitespace collapsed, truncated. Output is escaped at render. */
    private static function clean(string $value, int $max): string {
        $value = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value) ?? '';
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');

        return mb_strlen($value) > $max ? rtrim(mb_substr($value, 0, $max - 1)) . '…' : $value;
    }

    private static function validUrl(string $url): bool {
        if (strlen($url) > 500 || preg_match('/[\x00-\x20\x7F]/', $url)) {
            return false;
        }

        if ($url[0] === '/') {
            return !str_starts_with($url, '//') && !str_contains($url, '\\');
        }

        $parts = parse_url($url);

        return is_array($parts) && !empty($parts['host'])
            && in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true);
    }

    /** One cache namespace per user, so invalidation can never touch anyone else's entries. */
    private static function namespace(int $userId): string {
        return 'notif-' . $userId;
    }

    private function allowed(int $userId, string $type): bool {
        return self::isMandatory($type) || $this->preferences()->allows($userId, 'notifications_enabled');
    }

    private static function isMandatory(string $type): bool {
        return !empty(self::types()[$type]['mandatory']);
    }

    private function preferences(): UserPreference {
        return $this->preferences ??= new UserPreference(Database::connection());
    }

    private function forget(int $userId): void {
        $this->cache->invalidate(self::namespace($userId));
    }
}