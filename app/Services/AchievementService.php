<?php
namespace App\Services;

use App\Core\Logger;
use App\Database\Database;
use App\Models\Achievement;
use App\Models\AchievementGroup;
use App\Models\UserAchievement;
use App\Support\AchievementPresenter;
use App\Support\FileCache;
use PDO;
use PDOException;

/**
 * The single entry point for achievements.
 *
 * READ  (instance, via AchievementService::make()): cards(), earnedCount(), hasEarned(),
 *       definition(), definitions().
 * WRITE award(): the only way an award is created. syncDefinitions(): installs/updates the catalogue.
 *
 * Caching (reuses App\Support\FileCache): only two things are cached, and neither is time-sensitive.
 *   - 'achievement-catalogue' / 'catalogue' (TTL 600 s): definitions + groups, shared by everyone.
 *   - 'achievements-<userId>' / 'awards' (TTL 300 s): that member's [slug, earned_ts] list, newest first.
 * Cards, counts, grouping, ordering, hidden filtering and the seven-day New flag are computed on
 * every read from those two pieces, so New can never go stale and members can never see each other's data.
 * The TTLs are only a safety net; correctness comes from invalidation (a successful or repeated award
 * invalidates that member's namespace; a catalogue change invalidates the catalogue namespace).
 *
 * award() guarantees (and no more):
 *   - At most one row per (member, achievement): enforced by a unique key in the database. A single
 *     autocommit INSERT is the whole write; concurrent attempts cannot both succeed.
 *   - Duplicates return 'already_earned'. Every other database error is rethrown, never swallowed.
 *   - Cache invalidation and the notification run only after the INSERT has committed, never inside a
 *     transaction (award() refuses to run inside one).
 *   - NOTIFICATION DELIVERY IS AT-MOST-ONCE, NOT GUARANTEED. If the process dies after the commit, or
 *     NotificationService::send() returns null, the award stands, no notification exists, and nothing
 *     retries it: a later award() returns 'already_earned' and does not notify. A failure is logged
 *     (NotificationService logs the cause; this class logs the achievement context) and reported via
 *     the 'notified' / 'notification' fields. There is no outbox, retry or durable delivery.
 */
final class AchievementService {
    public const STATUS_GRANTED = 'granted';
    public const STATUS_ALREADY_EARNED = 'already_earned';

    private const CATALOGUE_NAMESPACE = 'achievement-catalogue';
    private const CATALOGUE_TTL = 600;
    private const AWARDS_TTL = 300;
    private const NOTIFICATION_TYPE = 'achievement';
    private const NOTIFICATION_URL = '/member/achievements';
    private const NOTIFICATION_CTA = 'View achievements';

    private static ?self $instance = null;
    private \Closure $clock;
    private \Closure $notifier;

    /**
     * $clock returns the current UNIX time; $notifier(userId, title, description, url, cta, slug) returns
     * the notification id or null. Both exist so tests are deterministic and can simulate failures.
     */
    public function __construct(
        private PDO $db,
        private Achievement $achievements,
        private AchievementGroup $groups,
        private UserAchievement $awards,
        private FileCache $cache,
        ?callable $clock = null,
        ?callable $notifier = null,
    ) {
        $this->clock = $clock !== null ? \Closure::fromCallable($clock) : static fn (): int => time();
        $this->notifier = $notifier !== null ? \Closure::fromCallable($notifier)
            : static fn (int $userId, string $title, ?string $description, string $url, string $cta, string $slug): ?int =>
                NotificationService::send($userId, self::NOTIFICATION_TYPE, $title, $description, $url, $cta, meta: $slug);
    }

    public static function make(): self {
        $db = Database::connection();

        return self::$instance ??= new self($db, new Achievement($db), new AchievementGroup($db),
            new UserAchievement($db), new FileCache(STORAGE_PATH . '/cache'));
    }

    public static function catalogueNamespace(): string {
        return self::CATALOGUE_NAMESPACE;
    }

    /** @internal Exposed for diagnostics and tests. */
    public static function awardsNamespace(int $memberId): string {
        return 'achievements-' . $memberId;
    }

    // =========================================================================
    // Read API
    // =========================================================================
    /**
     * TRUSTED/INTERNAL: includes hidden definitions. Never pass this to member-facing views.
     * @return array<string, array>
     */
    public function definitions(): array {
        return $this->catalogue()['definitions'];
    }

    /** TRUSTED/INTERNAL, see definitions(). */
    public function definition(string $slug): ?array {
        return $this->definitions()[$slug] ?? null;
    }

    /**
     * Normalized display cards for $memberId, as seen by $viewerId.
     * Hidden achievements are included ONLY when $viewerId === $memberId (the owner's own page).
     * Anyone else, including an anonymous viewer (null), never receives a hidden achievement or any
     * count, date, group or ordering derived from one.
     */
    public function cards(int $memberId, ?int $viewerId = null): array {
        $this->assertMember($memberId);

        return AchievementPresenter::cards($this->catalogue(), $this->awardRows($memberId),
            $this->now(), $viewerId !== null && $viewerId === $memberId);
    }

    /** Individual eligible awards visible to $viewerId (not the number of cards). */
    public function earnedCount(int $memberId, ?int $viewerId = null): int {
        return AchievementPresenter::earnedCount($this->cards($memberId, $viewerId));
    }

    /** TRUSTED/INTERNAL: reports hidden awards too (used by award logic, not by pages). */
    public function hasEarned(int $memberId, string $slug): bool {
        $this->assertMember($memberId);

        foreach ($this->awardRows($memberId) as $row) {
            if ($row['slug'] === $slug) {
                return true;
            }
        }

        return false;
    }

    /**
     * Everything the unlock banner needs for one achievement, or null when the slug is malformed or the
     * achievement no longer exists. Artwork that cannot be resolved falls back to the medal icon, so a
     * missing file never breaks the banner.
     *
     * @return array{slug:string,name:string,desc:string,art:array{type:string,value:string},url:string}|null
     */
    public function banner(string $slug): ?array {
        if (strlen($slug) > 64 || preg_match(AchievementPresenter::SLUG_PATTERN, $slug) !== 1) {
            return null;
        }

        $definition = $this->definition($slug);

        if ($definition === null) {
            return null;
        }

        return [
            'slug' => $slug,
            'name' => (string) $definition['name'],
            'desc' => (string) $definition['desc'],
            'art'  => $this->bannerArtwork($definition['artwork']),
            'url'  => self::NOTIFICATION_URL,
        ];
    }

    // =========================================================================
    // Write API
    // =========================================================================
    /**
     * @return array{status:string, earned_at:int, notified:bool, notification:?string}
     *         notification: null when sent (or when not applicable), else 'recipient_not_eligible' | 'send_failed' | 'suppressed'
     * @throws \InvalidArgumentException unknown member or achievement, or malformed input
     * @throws \LogicException           called inside an open transaction
     * @throws \Throwable                any unexpected database error (never swallowed)
     */
    public function award(int $memberId, string $slug, bool $notify = true): array {
        if ($this->db->inTransaction()) {
            throw new \LogicException('award() must not run inside an open transaction: cache invalidation and the '
                . 'notification only run after the award is committed.');
        }

        $this->assertMember($memberId);

        if (strlen($slug) > 64 || preg_match(AchievementPresenter::SLUG_PATTERN, $slug) !== 1) {
            throw new \InvalidArgumentException('Invalid achievement slug.');
        }

        $recipient = $this->awards->recipient($memberId);

        if ($recipient === null || $recipient['deleted_at'] !== null) {
            throw new \InvalidArgumentException("Member {$memberId} does not exist.");
        }

        $definition = $this->achievements->findBySlug($slug); // authoritative read, never the cache

        if ($definition === null) {
            throw new \InvalidArgumentException("Unknown achievement '{$slug}'.");
        }

        $achievementId = (int) $definition['id'];
        $now = $this->now();

        try {
            $this->awards->insert($memberId, $achievementId, gmdate('Y-m-d H:i:s', $now));
        } catch (PDOException $e) {
            if (!UserAchievement::isDuplicate($e)) {
                throw $e;
            }

            $earned = $this->awards->earnedTimestamp($memberId, $achievementId);

            if ($earned === null) {
                throw $e; // reported as a duplicate but the row is gone: do not claim "already earned"
            }

            // Self-heals a cache left stale by a crash between a previous commit and its invalidation.
            $this->forgetAwards($memberId);

            return ['status' => self::STATUS_ALREADY_EARNED, 'earned_at' => $earned,
                'notified' => false, 'notification' => null];
        }

        // The INSERT is committed (autocommit). Only now: invalidate, then notify.
        $this->forgetAwards($memberId);

        if (!$notify) {
            return ['status' => self::STATUS_GRANTED, 'earned_at' => $now, 'notified' => false, 'notification' => 'suppressed'];
        }

        [$notified, $reason] = $this->notifyAwarded($memberId, $recipient, $definition);

        return ['status' => self::STATUS_GRANTED, 'earned_at' => $now, 'notified' => $notified, 'notification' => $reason];
    }

    /**
     * Idempotent catalogue install: creates missing groups and definitions, updates ONLY catalogue-owned
     * fields of existing ones, never deletes anything and never touches awards. Everything is validated
     * first and applied in one transaction, so invalid input changes nothing.
     * Identity is the slug / group_key, which is never modified.
     *
     * @param array{groups?:array, definitions?:array} $catalogue
     * @return array{groups:array, definitions:array, warnings:string[]}
     */
    public function syncDefinitions(array $catalogue): array {
        if ($this->db->inTransaction()) {
            throw new \LogicException('syncDefinitions() must not run inside an open transaction.');
        }

        [$groups, $definitions] = $this->normalizeCatalogue($catalogue);

        $report = Database::transaction(function () use ($groups, $definitions): array {
            $report = [
                'groups'      => ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'orphans' => []],
                'definitions' => ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'orphans' => []],
                'warnings'    => [],
            ];
            $groupIds = [];

            foreach ($groups as $key => $row) {
                $existing = $this->groups->findByKey($key);

                if ($existing === null) {
                    $groupIds[$key] = $this->groups->create($row);
                    $report['groups']['created']++;
                    continue;
                }

                $groupIds[$key] = (int) $existing['id'];

                if (self::groupFingerprint($existing) === self::groupFingerprint($row)) {
                    $report['groups']['unchanged']++;
                } else {
                    $this->groups->update((int) $existing['id'], $row);
                    $report['groups']['updated']++;
                }
            }

            foreach ($definitions as $slug => $row) {
                $row['group_id'] = $row['group_key'] === null ? null : $groupIds[$row['group_key']];
                $existing = $this->achievements->findBySlug($slug);

                if ($existing === null) {
                    $this->achievements->create($row);
                    $report['definitions']['created']++;
                } elseif (self::definitionFingerprint($existing) === self::definitionFingerprint($row)) {
                    $report['definitions']['unchanged']++;
                } else {
                    $this->achievements->update((int) $existing['id'], $row);
                    $report['definitions']['updated']++;
                }

                if (in_array($row['artwork_type'], ['svg', 'image'], true)
                    && !is_file(PUBLIC_PATH . '/uploads/artwork/' . $row['artwork_value'])
                ) {
                    $report['warnings'][] = "'{$slug}': artwork file '{$row['artwork_value']}' is not in "
                        . 'public/uploads/artwork/ yet (the fallback icon will show).';
                }
            }

            $report['groups']['orphans'] = array_values(array_diff($this->groups->keys(), array_keys($groups)));
            $report['definitions']['orphans'] = array_values(
                array_diff($this->achievements->slugs(), array_keys($definitions)));

            return $report;
        });

        $changed = $report['groups']['created'] + $report['groups']['updated']
            + $report['definitions']['created'] + $report['definitions']['updated'];

        if ($changed > 0) {
            try {
                $this->cache->invalidate(self::CATALOGUE_NAMESPACE); // after commit
            } catch (\Throwable $e) {
                Logger::error($e);
            }
        }

        return $report;
    }

    // =========================================================================
    // Internals
    // =========================================================================
    private function now(): int {
        return (int) ($this->clock)();
    }

    private function assertMember(int $memberId): void {
        if ($memberId < 1) {
            throw new \InvalidArgumentException('Invalid member id.');
        }
    }

    /** @return array{type:string,value:string} 'image' (a same-origin file that exists) or 'icon' (Font Awesome class). */
    private function bannerArtwork(array $artwork): array {
        $fallback = ['type' => 'icon', 'value' => 'fa-medal'];
        $type = (string) ($artwork['type'] ?? '');
        $value = (string) ($artwork['value'] ?? '');

        if ($type === 'icon') {
            return preg_match('/^fa-[a-z0-9-]{1,36}$/', $value) === 1 ? ['type' => 'icon', 'value' => $value] : $fallback;
        }

        if ($type === 'svg' || $type === 'image') {
            $file = basename($value);

            if ($file !== '' && $file === $value && is_file(PUBLIC_PATH . '/uploads/artwork/' . $file)) {
                return ['type' => 'image', 'value' => '/uploads/artwork/' . rawurlencode($file)];
            }
        }

        return $fallback;
    }

    private function catalogue(): array {
        return $this->cache->remember(self::CATALOGUE_NAMESPACE, 'catalogue', self::CATALOGUE_TTL,
            fn (): array => $this->loadCatalogue());
    }

    private function awardRows(int $memberId): array {
        return $this->cache->remember(self::awardsNamespace($memberId), 'awards', self::AWARDS_TTL,
            fn (): array => $this->awards->earnedByUser($memberId));
    }

    private function loadCatalogue(): array {
        $groups = [];
        foreach ($this->groups->all() as $row) {
            $groups[(string) $row['group_key']] = [
                'group_key' => (string) $row['group_key'],
                'name'      => (string) $row['name'],
                'desc'      => (string) ($row['description'] ?? ''),
                'artwork'   => $row['artwork_type'] === null ? null
                    : ['type' => (string) $row['artwork_type'], 'value' => (string) $row['artwork_value']],
            ];
        }

        $definitions = [];
        foreach ($this->achievements->all() as $row) {
            $definitions[(string) $row['slug']] = [
                'id'        => (string) $row['slug'],
                'name'      => (string) $row['name'],
                'desc'      => (string) $row['description'],
                'story'     => (string) ($row['story'] ?? ''),
                'artwork'   => ['type' => (string) $row['artwork_type'], 'value' => (string) $row['artwork_value']],
                'is_hidden' => (bool) (int) $row['is_hidden'],
                'group_key' => $row['group_key'] === null ? null : (string) $row['group_key'],
            ];
        }

        return ['groups' => $groups, 'definitions' => $definitions];
    }

    private function forgetAwards(int $memberId): void {
        try {
            $this->cache->invalidate(self::awardsNamespace($memberId));
        } catch (\Throwable $e) {
            Logger::error($e); // a cache problem must never turn a persisted award into a failure
        }
    }

    /** @return array{0:bool, 1:?string} */
    private function notifyAwarded(int $memberId, array $recipient, array $definition): array {
        $roles = NotificationService::types()[self::NOTIFICATION_TYPE]['roles'] ?? [];

        if (!in_array($recipient['role'], $roles, true) || $recipient['banned_at'] !== null) {
            return [false, 'recipient_not_eligible']; // e.g. an admin: expected, not an error
        }

        try {
            $id = ($this->notifier)($memberId, 'Achievement unlocked: ' . $definition['name'],
                (string) $definition['description'], self::NOTIFICATION_URL, self::NOTIFICATION_CTA,
                (string) $definition['slug']);
        } catch (\Throwable $e) {
            Logger::error($e);
            $id = null;
        }

        if ($id === null) {
            Logger::error(new \RuntimeException("Achievement '{$definition['slug']}' was awarded to user "
                . "{$memberId} but its notification was not created."));

            return [false, 'send_failed'];
        }

        return [true, null];
    }

    /** @return array{0:array<string,array>, 1:array<string,array>} normalized [groups, definitions] */
    private function normalizeCatalogue(array $catalogue): array {
        $rawGroups = $catalogue['groups'] ?? [];
        $rawDefs = $catalogue['definitions'] ?? [];

        if (!is_array($rawGroups) || !is_array($rawDefs)) {
            throw new \InvalidArgumentException('The catalogue needs "groups" and "definitions" arrays.');
        }

        $errors = [];
        $groups = [];
        $defs = [];

        $text = static function (mixed $v, int $min, int $max, string $label, array &$errors): ?string {
            if (!is_string($v) || mb_strlen(trim($v)) < $min || mb_strlen(trim($v)) > $max) {
                $errors[] = "{$label} must be text of {$min}-{$max} characters.";
                return null;
            }
            return trim($v);
        };

        foreach ($rawGroups as $key => $g) {
            $key = (string) $key;
            $label = "group '{$key}'";

            if (strlen($key) > 40 || preg_match(AchievementPresenter::SLUG_PATTERN, $key) !== 1) {
                $errors[] = "{$label}: key must be lowercase letters, digits and hyphens, starting with a letter (max 40).";
            }
            if (!is_array($g)) {
                $errors[] = "{$label}: must be an array.";
                continue;
            }

            $name = $text($g['name'] ?? null, 1, 80, "{$label} name", $errors);
            $desc = $g['description'] ?? null;
            if ($desc !== null && (!is_string($desc) || mb_strlen(trim($desc)) > 255)) {
                $errors[] = "{$label}: description must be at most 255 characters.";
                $desc = null;
            }
            $art = $g['artwork'] ?? null;
            if ($art !== null && ($artError = AchievementPresenter::artworkFormatError($art)) !== null) {
                $errors[] = "{$label}: {$artError}.";
            }

            $groups[$key] = [
                'group_key'     => $key,
                'name'          => $name,
                'description'   => $desc === null || trim($desc) === '' ? null : trim($desc),
                'artwork_type'  => is_array($art) ? ($art['type'] ?? null) : null,
                'artwork_value' => is_array($art) ? ($art['value'] ?? null) : null,
            ];
        }

        foreach ($rawDefs as $slug => $d) {
            $slug = (string) $slug;
            $label = "definition '{$slug}'";

            if (strlen($slug) > 64 || preg_match(AchievementPresenter::SLUG_PATTERN, $slug) !== 1) {
                $errors[] = "{$label}: slug must be lowercase letters, digits and hyphens, starting with a letter (max 64).";
            }
            if (!is_array($d)) {
                $errors[] = "{$label}: must be an array.";
                continue;
            }

            $name = $text($d['name'] ?? null, 1, 80, "{$label} name", $errors);
            $desc = $text($d['description'] ?? null, 1, 255, "{$label} description", $errors);
            $story = $d['story'] ?? null;
            if ($story !== null && (!is_string($story) || mb_strlen(trim($story)) > 2000)) {
                $errors[] = "{$label}: story must be at most 2000 characters.";
                $story = null;
            }
            $art = $d['artwork'] ?? null;
            if (($artError = AchievementPresenter::artworkFormatError($art)) !== null) {
                $errors[] = "{$label}: {$artError}.";
            }
            if (!is_bool($d['is_hidden'] ?? false)) {
                $errors[] = "{$label}: is_hidden must be true or false.";
            }
            $groupKey = $d['group_key'] ?? null;
            if ($groupKey !== null && (!is_string($groupKey) || !isset($rawGroups[$groupKey]))) {
                $errors[] = "{$label}: group_key '" . (is_string($groupKey) ? $groupKey : '?') . "' is not in the catalogue groups.";
                $groupKey = null;
            }

            $defs[$slug] = [
                'slug'          => $slug,
                'name'          => $name,
                'description'   => $desc,
                'story'         => $story === null || trim($story) === '' ? null : trim($story),
                'artwork_type'  => is_array($art) ? ($art['type'] ?? null) : null,
                'artwork_value' => is_array($art) ? ($art['value'] ?? null) : null,
                'is_hidden'     => (int) (bool) ($d['is_hidden'] ?? false),
                'group_key'     => $groupKey,
            ];
        }

        if ($errors) {
            throw new \InvalidArgumentException("Invalid achievement catalogue:\n- " . implode("\n- ", $errors));
        }

        return [$groups, $defs];
    }

    private static function groupFingerprint(array $r): array {
        return [
            (string) $r['name'],
            $r['description'] === null ? null : (string) $r['description'],
            $r['artwork_type'] === null ? null : (string) $r['artwork_type'],
            $r['artwork_value'] === null ? null : (string) $r['artwork_value'],
        ];
    }

    private static function definitionFingerprint(array $r): array {
        return [
            (string) $r['name'],
            (string) $r['description'],
            $r['story'] === null ? null : (string) $r['story'],
            (string) $r['artwork_type'],
            (string) $r['artwork_value'],
            (int) $r['is_hidden'],
            $r['group_id'] === null ? null : (int) $r['group_id'],
        ];
    }
}