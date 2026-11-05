<?php
namespace App\Support;

/**
 * Pure presentation rules for achievements. No database, cache or clock; the only global is
 * PUBLIC_PATH, used for the artwork folder when none is passed (tests pass their own).
 *
 * catalogue: ['definitions' => [slug => def], 'groups' => [group_key => group]]
 *   def   : id (slug), name, desc, story, artwork{type,value}, is_hidden, group_key|null
 *   group : group_key, name, desc, artwork{type,value}|null
 * awards  : list of ['slug' => string, 'earned_ts' => int (UTC epoch)]
 *
 * Hidden achievements are removed BEFORE grouping, counting, dating and ordering when
 * $includeHidden is false, so nothing about them can leak through any derived value.
 */
final class AchievementPresenter {
    public const SLUG_PATTERN = '/^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/D';
    public const NEW_WINDOW_SECONDS = 604800; // 7 days
    public const FALLBACK_ICON = 'fa-solid fa-medal';
    public const ARTWORK_URL = '/uploads/artwork/';

    public static function fallbackArtwork(): array {
        return ['type' => 'icon', 'value' => self::FALLBACK_ICON, 'url' => null, 'is_fallback' => true];
    }

    /** Write-time check (format only). Returns an error message, or null when valid. */
    public static function artworkFormatError(mixed $raw): ?string {
        if (!is_array($raw) || !is_string($raw['type'] ?? null) || !is_string($raw['value'] ?? null)) {
            return 'artwork needs a string "type" and a string "value"';
        }

        $value = $raw['value'];

        switch ($raw['type']) {
            case 'icon':
                return preg_match('/^fa-(?:solid|regular|brands) fa-[a-z0-9]+(?:-[a-z0-9]+)*$/D', $value) === 1
                    ? null : 'icon artwork must look like "fa-solid fa-star"';
            case 'svg':
                return preg_match('/^[a-z0-9][a-z0-9_-]{0,63}\.svg$/D', $value) === 1
                    ? null : 'svg artwork must be a bare lowercase filename ending in .svg';
            case 'image':
                return preg_match('/^[a-z0-9][a-z0-9_-]{0,63}\.(?:png|webp|jpe?g)$/D', $value) === 1
                    ? null : 'image artwork must be a bare lowercase filename ending in .png, .webp, .jpg or .jpeg';
            default:
                return 'artwork type must be "icon", "svg" or "image"';
        }
    }

    /**
     * Render-time normalisation. Invalid artwork, or an svg/image file missing from the artwork
     * folder, becomes the fallback icon. Only bare filenames under /uploads/artwork/ are ever
     * produced, never arbitrary URLs or paths.
     */
    public static function artwork(mixed $raw, ?string $artworkDir = null): array {
        if (self::artworkFormatError($raw) !== null) {
            return self::fallbackArtwork();
        }

        if ($raw['type'] === 'icon') {
            return ['type' => 'icon', 'value' => $raw['value'], 'url' => null, 'is_fallback' => false];
        }

        $dir = rtrim($artworkDir ?? (PUBLIC_PATH . '/uploads/artwork'), '/\\');

        if (!is_file($dir . DIRECTORY_SEPARATOR . $raw['value'])) {
            return self::fallbackArtwork();
        }

        return [
            'type'        => $raw['type'],
            'value'       => $raw['value'],
            'url'         => self::ARTWORK_URL . $raw['value'],
            'is_fallback' => false,
        ];
    }

    /** New = 0 <= age <= 7 days, evaluated at read time against $now. Never stored. */
    public static function isNew(int $earnedAt, int $now): bool {
        $age = $now - $earnedAt;

        return $age >= 0 && $age <= self::NEW_WINDOW_SECONDS;
    }

    /** Month and year in the application's default timezone, like the rest of the member area. */
    public static function earnedLine(int $earnedAt): string {
        return 'Earned at ' . date('M Y', $earnedAt);
    }

    /**
     * Cards, New first, then newest first. Groups collapse only when 2+ eligible awards share an
     * explicit, usable group; a group with one eligible award renders as an ordinary card.
     */
    public static function cards(array $catalogue, array $awards, int $now, bool $includeHidden): array {
        $definitions = is_array($catalogue['definitions'] ?? null) ? $catalogue['definitions'] : [];
        $groups      = is_array($catalogue['groups'] ?? null) ? $catalogue['groups'] : [];

        $earnedBySlug = [];
        foreach ($awards as $award) {
            $slug     = is_array($award) ? ($award['slug'] ?? null) : null;
            $earnedAt = is_array($award) ? ($award['earned_ts'] ?? null) : null;

            if (!is_string($slug) || !is_int($earnedAt) || !isset($definitions[$slug]) || $earnedAt > $now) {
                continue;
            }
            if (!$includeHidden && !empty($definitions[$slug]['is_hidden'])) {
                continue;
            }
            if (!isset($earnedBySlug[$slug]) || $earnedAt < $earnedBySlug[$slug]) {
                $earnedBySlug[$slug] = $earnedAt;
            }
        }

        $items = [];
        foreach ($earnedBySlug as $slug => $earnedAt) {
            $slug = (string) $slug;
            $def  = $definitions[$slug];
            $key  = $def['group_key'] ?? null;

            $items[] = [
                'id'          => $slug,
                'name'        => (string) ($def['name'] ?? ''),
                'desc'        => (string) ($def['desc'] ?? ''),
                'story'       => (string) ($def['story'] ?? ''),
                'artwork'     => self::artwork($def['artwork'] ?? null),
                'group_key'   => is_string($key) && $key !== '' ? $key : null,
                'earned_at'   => $earnedAt,
                'earned_line' => self::earnedLine($earnedAt),
                'is_new'      => self::isNew($earnedAt, $now),
            ];
        }

        usort($items, static fn (array $a, array $b): int =>
            [$b['earned_at'], $a['id']] <=> [$a['earned_at'], $b['id']]);

        $cards = [];
        $byGroup = [];
        foreach ($items as $item) {
            $key = $item['group_key'];

            if ($key !== null && isset($groups[$key]) && trim((string) ($groups[$key]['name'] ?? '')) !== '') {
                $byGroup[$key][] = $item;
                continue;
            }
            $cards[] = self::singleCard($item);
        }

        foreach ($byGroup as $key => $groupItems) {
            $cards[] = count($groupItems) >= 2
                ? self::groupCard((string) $key, $groups[$key], $groupItems)
                : self::singleCard($groupItems[0]);
        }

        usort($cards, static fn (array $a, array $b): int =>
            [(int) $b['is_new'], $b['sort_at'], $a['key']] <=> [(int) $a['is_new'], $a['sort_at'], $b['key']]);

        return $cards;
    }

    /** Individual eligible awards, NOT rendered cards. */
    public static function earnedCount(array $cards): int {
        return array_sum(array_map(static fn (array $c): int => count($c['items']), $cards));
    }

    /**
     * Compact dashboard rows: at most one per card, so a group never repeats. Takes cards exactly as
     * AchievementService::cards() returned them (already viewer-filtered, grouped and ordered), so
     * nothing about a hidden award can reach a row.
     */
    public static function dashboardRows(array $cards, int $limit): array {
        $rows = [];

        foreach (array_slice($cards, 0, max(0, $limit)) as $card) {
            $latest = $card['items'][0] ?? null;

            if (!is_array($latest)) {
                continue;
            }

            $rows[] = [
                'artwork' => $card['artwork'],
                'name'    => (string) $card['name'],
                'text'    => (string) $latest['desc'],
                'time'    => (string) $card['earned_line'], // group: newest eligible award's date
            ];
        }

        return $rows;
    }

    private static function singleCard(array $item): array {
        return [
            'key' => $item['id'], 'kind' => 'single', 'name' => $item['name'], 'desc' => $item['desc'],
            'artwork' => $item['artwork'], 'earned_line' => $item['earned_line'], 'is_new' => $item['is_new'],
            'count' => null, 'sort_at' => $item['earned_at'], 'items' => [$item],
        ];
    }

    private static function groupCard(string $key, array $group, array $items): array {
        return [
            'key'         => 'group:' . $key,
            'kind'        => 'group',
            'name'        => (string) $group['name'],
            'desc'        => (string) ($group['desc'] ?? ''),
            'artwork'     => self::artwork($group['artwork'] ?? null),
            'earned_line' => $items[0]['earned_line'], // newest eligible award's own date
            'is_new'      => in_array(true, array_column($items, 'is_new'), true),
            'count'       => count($items),
            'sort_at'     => $items[0]['earned_at'],
            'items'       => $items,
        ];
    }
}