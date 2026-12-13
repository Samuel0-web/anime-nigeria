<?php
declare(strict_types=1);

namespace App\Services\Awards;

/**
 * Builds the frozen public record of an edition. Pure: it reads nothing and writes nothing. Vote counts are used
 * only to decide the order of the nominees; no count, rank or percentage is ever put in the payload.
 */
final class ArchiveSnapshot {
    public const VERSION = 1;

    /**
     * Final order: the winner first; then the other nominees of a runoff that was not voided, by runoff votes;
     * then everyone else by original votes. Equal votes are alphabetical, ignoring case.
     *
     * @param array<int, string> $titles every official nominee of the category: id => title
     * @param array<int, int> $original id => original votes
     * @param array<int, int>|null $runoff id => runoff votes, or null when no valid runoff happened
     * @return list<int>
     */
    public static function order(array $titles, int $winnerId, array $original, ?array $runoff): array {
        $byVotes = static function (array $ids, array $votes) use ($titles): array {
            usort($ids, static fn (int $a, int $b): int => (($votes[$b] ?? 0) <=> ($votes[$a] ?? 0))
                ?: strcmp(mb_strtolower($titles[$a]), mb_strtolower($titles[$b]))
                ?: ($a <=> $b));

            return $ids;
        };
        $others = array_values(array_diff(array_keys($titles), [$winnerId]));
        $inRunoff = $runoff === null ? [] : array_values(array_intersect($others, array_keys($runoff)));
        $rest = array_values(array_diff($others, $inRunoff));

        return [$winnerId, ...$byVotes($inRunoff, $runoff ?? []), ...$byVotes($rest, $original)];
    }

    /**
     * @param array<string, mixed> $edition the anaa_editions row
     * @param list<array<string, mixed>> $categories as ArchiveService::material() returns them
     * @param array<string, string> $images source path => archived path
     */
    public static function build(array $edition, array $categories, array $images, string $archivedAt): string {
        $image = static fn (?string $source): ?string => $source === null || $source === '' ? null : $images[$source];
        $out = [];

        foreach ($categories as $category) {
            $titles = array_map(static fn (array $n): string => $n['title'], $category['nominees']);
            $nominees = [];

            foreach (self::order($titles, $category['winner_id'], $category['original'], $category['runoff']) as $id) {
                $nominee = $category['nominees'][$id];
                $nominees[] = [
                    'title' => $nominee['title'],
                    'parent_title' => $nominee['parent_title'],
                    'image' => $image($nominee['image']),
                    'winner' => $id === $category['winner_id'],
                ];
            }

            $out[] = [
                'slug' => $category['slug'],
                'name' => $category['name'],
                'blurb' => $category['blurb'],
                'description' => $category['description'],
                'accent' => $category['accent'],
                'entry_type' => $category['entry_type'],
                'image' => $image($category['image']),
                'nominees' => $nominees,
            ];
        }

        // Unicode stays escaped, so the stored bytes (and their checksum) are the same under any charset.
        return json_encode([
            'version' => self::VERSION,
            'edition' => [
                'id' => (int) $edition['id'],
                'year' => (int) $edition['award_year'],
                'description' => $edition['description'],
                'hero' => ['image' => $image($edition['hero_image']), 'alt' => $edition['hero_image_alt']],
                'eligibility' => ['start' => $edition['eligibility_start'], 'end' => $edition['eligibility_end']],
                'winners_published_at' => $edition['winners_published_at'],
                'archived_at' => $archivedAt,
            ],
            'categories' => $out,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}