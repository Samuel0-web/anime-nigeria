<?php
declare(strict_types=1);

namespace App\Services\Awards;

use App\Database\Database;
use App\Models\AnaaCategory;
use App\Models\AnaaEdition;
use App\Models\AnaaEntry;
use App\Models\AnaaPotentialNominee;
use App\Services\AnnouncementService;
use App\Services\AuditService;

/**
 * The admin-curated potential nominees. Only a published shortlist is visible to members, and only
 * its candidates can be nominated. Editable in coming_soon, before publication; publishing locks it.
 */
final class ShortlistService {
    private const MAX_BATCH = 100;
    private const PAGE = 200;
    private const SCAN_LIMIT = 2000;
    private const ISO = 'Y-m-d\TH:i:s\Z';

    private static ?self $instance = null;

    public function __construct(private AnaaEdition $editions, private AnaaCategory $categories,
        private AnaaEntry $entries, private AnaaPotentialNominee $nominees
    ) {}

    public static function make(): self {
        $db = Database::connection();

        return self::$instance ??= new self(new AnaaEdition($db), new AnaaCategory($db), new AnaaEntry($db),
            new AnaaPotentialNominee($db));
    }

    // =========================================================================
    // Reading
    // =========================================================================
    /** Every category with its candidates, exactly as members will see them once published. */
    public function list(int $editionId): array {
        $edition = $this->editions->find($editionId);

        if ($edition === null) {
            return Result::fail('Edition not found.', 404);
        }

        $byCategory = [];

        foreach ($this->nominees->forEdition($editionId) as $row) {
            $byCategory[(int) $row['category_id']][] = $this->presentCandidate($row);
        }

        $categories = [];

        foreach ($this->categories->forEdition($editionId) as $category) {
            [$min, $max] = $this->limits($category, $edition);
            $candidates = $byCategory[(int) $category['id']] ?? [];
            $categories[] = [
                'category' => [
                    'id' => (int) $category['id'],
                    'slug' => (string) $category['slug'],
                    'name' => (string) $category['name'],
                    'entry_type' => (string) $category['entry_type'],
                    'is_active' => (bool) $category['is_active'],
                ],
                'minimum' => $min,
                'maximum' => $max,
                'count' => count($candidates),
                'candidates' => $candidates,
            ];
        }

        $published = $edition['shortlist_published_at'];

        return Result::ok([
            'published' => $published !== null,
            'published_at' => $published === null ? null : DailyWindow::parse((string) $published)->format(self::ISO),
            'locked' => $published !== null || $edition['phase'] !== 'coming_soon',
            'categories' => $categories,
        ]);
    }

    /**
     * Eligible entries the admin can still add to a category: right type, matching the category's
     * filter, not archived and not already on its shortlist. The filter is applied in PHP over at
     * most 2000 eligible entries of that type, which is plenty for an edition's catalogue.
     */
    public function picker(int $categoryId, array $query): array {
        $category = $this->categories->find($categoryId);

        if ($category === null) {
            return Result::fail('Category not found.', 404);
        }

        $edition = $this->editions->find((int) $category['edition_id']);
        $filter = $category['filter_json'] === null ? null : json_decode((string) $category['filter_json'], true);
        $q = is_string($query['q'] ?? null) ? Input::clean($query['q']) : '';
        $offset = max(0, (int) ($query['offset'] ?? 0));
        $limit = min(100, max(1, (int) ($query['limit'] ?? 25)));
        $taken = array_flip($this->nominees->entryIdsForCategory($categoryId));
        $matches = [];
        $scanned = 0;
        $filters = ['entry_type' => (string) $category['entry_type'], 'status' => 'eligible'];

        if ($q !== '') {
            $filters['q'] = mb_substr($q, 0, 100);
        }

        for ($page = 0; $scanned < self::SCAN_LIMIT; $page++) {
            $rows = $this->entries->search($filters, (int) $edition['id'], $page * self::PAGE, self::PAGE);

            foreach ($rows as $row) {
                $scanned++;
                $attributes = json_decode((string) ($row['attributes'] ?? ''), true);

                if (!isset($taken[(int) $row['id']])
                    && Vocabulary::matchesFilter(is_array($filter) ? $filter : null,
                        is_array($attributes) ? $attributes : [], (bool) $row['is_new'])
                ) {
                    $matches[] = $row;
                }
            }

            if (count($rows) < self::PAGE) {
                break;
            }
        }

        $catalogue = CatalogueService::make();

        return Result::ok([
            'items' => array_map([$catalogue, 'present'], array_slice($matches, $offset, $limit)),
            'total' => count($matches),
            'has_more' => $offset + $limit < count($matches),
        ]);
    }

    // =========================================================================
    // Writing
    // =========================================================================
    /** @param mixed $entryIds list of catalogue entry ids. All or nothing. */
    public function add(int $categoryId, mixed $entryIds, array $user): array {
        return Result::run(function () use ($categoryId, $entryIds, $user): array {
            Guard::staff($user);
            $ids = self::ids($entryIds);

            if ($ids === []) {
                throw new AwardsException('Select between 1 and ' . self::MAX_BATCH . ' entries.', 422);
            }

            return Database::transaction(function () use ($categoryId, $ids, $user): array {
                [$edition, $category] = $this->lockCategory($categoryId);
                $this->assertEditable($edition);

                if ((int) $category['is_active'] !== 1) {
                    throw new AwardsException('This category is not active.', 422);
                }

                $filter = $category['filter_json'] === null ? null : json_decode((string) $category['filter_json'], true);
                $existing = array_flip($this->nominees->entryIdsForCategory($categoryId));
                [, $max] = $this->limits($category, $edition);
                $errors = [];

                foreach ($ids as $id) {
                    $entry = $this->entries->findForEdition($id, (int) $edition['id']);

                    if ($entry === null) {
                        $errors[(string) $id] = 'Entry not found.';
                    } elseif (isset($existing[$id])) {
                        $errors[(string) $id] = 'Already on this shortlist.';
                    } else {
                        $problem = $this->problem($entry, $category, is_array($filter) ? $filter : null);
                        $problem === null || $errors[(string) $id] = $problem;
                    }
                }

                if ($errors === [] && count($existing) + count($ids) > $max) {
                    $errors['limit'] = "This category allows at most {$max} candidates.";
                }

                if ($errors !== []) {
                    throw new AwardsException('Some entries could not be added. Nothing was changed.', 422, $errors);
                }

                $position = $this->nominees->nextPosition($categoryId);

                try {
                    foreach ($ids as $id) {
                        $this->nominees->add((int) $edition['id'], $categoryId, $id, $position++, (int) $user['id']);
                    }
                } catch (\PDOException $e) {
                    throw (int) ($e->errorInfo[1] ?? 0) === 1062
                        ? new AwardsException('The shortlist changed while you were adding. Refresh and try again.', 409) : $e;
                }

                AuditService::record('anaa.shortlist.added', 'anaa_category', (string) $categoryId, 'success',
                    ['award_year' => (int) $edition['award_year'], 'slug' => (string) $category['slug'], 'count' => count($ids)],
                    AuditService::actorFrom($user));

                return Result::ok(['added' => count($ids)], 'Candidates added.');
            });
        });
    }

    public function remove(int $categoryId, mixed $entryIds, array $user): array {
        return Result::run(function () use ($categoryId, $entryIds, $user): array {
            Guard::staff($user);
            $ids = self::ids($entryIds);

            if ($ids === []) {
                throw new AwardsException('Select between 1 and ' . self::MAX_BATCH . ' entries.', 422);
            }

            return Database::transaction(function () use ($categoryId, $ids, $user): array {
                [$edition, $category] = $this->lockCategory($categoryId);
                $this->assertEditable($edition);
                $removed = $this->nominees->remove($categoryId, $ids);

                if ($removed > 0) {
                    AuditService::record('anaa.shortlist.removed', 'anaa_category', (string) $categoryId, 'success',
                        ['award_year' => (int) $edition['award_year'], 'slug' => (string) $category['slug'], 'count' => $removed],
                        AuditService::actorFrom($user));
                }

                return Result::ok(['removed' => $removed], $removed > 0 ? 'Candidates removed.' : 'Nothing to remove.');
            });
        });
    }

    /** Locks the shortlist and makes it visible to members. Every active category must be complete. */
    public function publish(int $editionId, array $user): array {
        return Result::run(function () use ($editionId, $user): array {
            Guard::staff($user);

            return Database::transaction(function () use ($editionId, $user): array {
                $edition = $this->editions->find($editionId, true);

                if ($edition === null) {
                    throw new AwardsException('Edition not found.', 404);
                }

                EditionService::assertWritable($edition);

                if ($edition['phase'] !== 'coming_soon') {
                    throw new AwardsException('The shortlist can only be published before nominations open.', 409);
                }

                if ($edition['shortlist_published_at'] !== null) {
                    return Result::ok([], 'The shortlist is already published.');
                }

                $errors = [];
                $categories = 0;
                $candidates = 0;

                foreach ($this->categories->forEdition($editionId) as $category) {
                    if ((int) $category['is_active'] !== 1) {
                        continue;
                    }

                    $categories++;
                    [$min, $max] = $this->limits($category, $edition);
                    $filter = $category['filter_json'] === null ? null : json_decode((string) $category['filter_json'], true);
                    $rows = $this->nominees->forCategory((int) $category['id']);
                    $candidates += count($rows);
                    $stale = count(array_filter($rows, fn (array $row): bool
                        => $this->problem($row, $category, is_array($filter) ? $filter : null) !== null));

                    if (count($rows) < $min || count($rows) > $max) {
                        $errors[(string) $category['slug']] = "{$category['name']} needs {$min} to {$max} candidates (it has " . count($rows) . ').';
                    } elseif ($stale > 0) {
                        $errors[(string) $category['slug']] = "{$category['name']} has {$stale} candidate(s) that are archived, ineligible or no longer match the filter.";
                    }
                }

                if ($categories === 0) {
                    throw new AwardsException('Add at least one active category first.', 422);
                }

                if ($errors !== []) {
                    throw new AwardsException('The shortlist is not ready to publish.', 422, $errors);
                }

                $this->editions->setShortlistPublished($editionId, DailyWindow::now()->format(DailyWindow::DATETIME_FORMAT));
                AuditService::record('anaa.shortlist.published', 'anaa_edition', (string) $editionId, 'success',
                    ['award_year' => (int) $edition['award_year'], 'categories' => $categories, 'candidates' => $candidates],
                    AuditService::actorFrom($user));

                return Result::ok(['categories' => $categories, 'candidates' => $candidates], 'Shortlist published.');
            });
        });
    }

    /** Allowed only until nominations start. */
    public function unpublish(int $editionId, array $user): array {
        return Result::run(function () use ($editionId, $user): array {
            Guard::staff($user);

            return Database::transaction(function () use ($editionId, $user): array {
                $edition = $this->editions->find($editionId, true);

                if ($edition === null) {
                    throw new AwardsException('Edition not found.', 404);
                }

                EditionService::assertWritable($edition);

                if ($edition['phase'] !== 'coming_soon') {
                    throw new AwardsException('The shortlist cannot be unpublished once nominations have opened.', 409);
                }

                if ($edition['shortlist_published_at'] === null) {
                    return Result::ok([], 'The shortlist is not published.');
                }

                $this->editions->setShortlistPublished($editionId, null);
                AuditService::record('anaa.shortlist.unpublished', 'anaa_edition', (string) $editionId, 'success',
                    ['award_year' => (int) $edition['award_year']], AuditService::actorFrom($user));

                return Result::ok([], 'Shortlist unpublished.');
            });
        });
    }

    // =========================================================================
    // Presentation
    // =========================================================================
    public function presentCandidate(array $row): array {
        $attributes = json_decode((string) ($row['attributes'] ?? ''), true);

        return [
            'id' => (int) $row['id'],
            'entry_id' => (int) $row['entry_id'],
            'entry_type' => (string) $row['entry_type'],
            'title' => (string) $row['title'],
            'parent_title' => $row['parent_title'],
            'image_url' => AnnouncementService::resolveImageUrl($row['image']),
            'attributes' => is_array($attributes) ? $attributes : [],
            'is_new' => (bool) ($row['is_new'] ?? false),
            'position' => (int) $row['position'],
        ];
    }

    // =========================================================================
    // Internals
    // =========================================================================
    /** @return array{0: array<string, mixed>, 1: array<string, mixed>} edition (locked) and category */
    private function lockCategory(int $categoryId): array {
        $probe = $this->categories->find($categoryId);

        if ($probe === null) {
            throw new AwardsException('Category not found.', 404);
        }

        $edition = $this->editions->find((int) $probe['edition_id'], true);
        $category = $this->categories->find($categoryId);

        if ($edition === null || $category === null) {
            throw new AwardsException('Category not found.', 404);
        }

        return [$edition, $category];
    }

    private function assertEditable(array $edition): void {
        EditionService::assertWritable($edition);

        if ($edition['phase'] !== 'coming_soon') {
            throw new AwardsException('The shortlist can only change before nominations open.', 409);
        }

        if ($edition['shortlist_published_at'] !== null) {
            throw new AwardsException('The shortlist is published. Unpublish it to make changes.', 409);
        }
    }

    /** @return array{0: int, 1: int} the least and most candidates a category may have */
    private function limits(array $category, array $edition): array {
        return [
            (int) ($category['official_limit'] ?? $edition['default_official_limit']),
            (int) ($category['shortlist_limit'] ?? $edition['default_shortlist_size']),
        ];
    }

    /**
     * Why an entry cannot be a candidate in a category, or null. Works on a catalogue row from
     * findForEdition() and on a shortlist row (both carry archived_at, entry_type, is_eligible,
     * attributes and is_new).
     */
    private function problem(array $entry, array $category, ?array $filter): ?string {
        if ($entry['archived_at'] !== null) {
            return 'This entry is archived.';
        }

        if ($entry['entry_type'] !== $category['entry_type']) {
            return 'This entry is the wrong type for the category.';
        }

        if ($entry['is_eligible'] === null || (int) $entry['is_eligible'] !== 1) {
            return 'This entry is not eligible in this edition.';
        }

        $attributes = json_decode((string) ($entry['attributes'] ?? ''), true);

        if (!Vocabulary::matchesFilter($filter, is_array($attributes) ? $attributes : [], (bool) $entry['is_new'])) {
            return "This entry does not match the category's filter.";
        }

        return null;
    }

    /** @return list<int> */
    private static function ids(mixed $values): array {
        $ids = [];

        foreach (is_array($values) ? $values : [] as $value) {
            $id = Input::intIn($value, 1, 999999999);

            if ($id !== null) {
                $ids[$id] = $id;
            }
        }

        return count($ids) > self::MAX_BATCH ? [] : array_values($ids);
    }
}