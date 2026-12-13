<?php
declare(strict_types=1);

namespace App\Services\Awards;

use App\Core\Logger;
use App\Database\Database;
use App\Models\AnaaEdition;
use App\Models\AnaaEntry;
use App\Models\AnaaEntryEligibility;
use App\Models\AnaaImageReferences;
use App\Services\AnnouncementService;
use App\Services\AuditService;
use App\Support\ImageUpload;

/**
 * The catalogue: entries independent of any edition, plus their per-edition eligibility. Entries are
 * archived, never deleted. Eligibility follows the edition's own rules:
 *  - an anime is eligible only if its release date is inside the edition's eligibility dates
 *  - everything else is eligible only if its anime is eligible in that edition
 *  - making an anime ineligible cascades to its children, in the same transaction
 *  - eligibility only changes while the edition is in coming_soon
 */
final class CatalogueService {
    private const IMAGE_MAX_BYTES = 5 * 1024 * 1024;
    private const MAX_BULK = 200;
    private const LIST_LIMIT = 100;

    private static ?self $instance = null;

    public function __construct(private AnaaEntry $entries, private AnaaEntryEligibility $eligibility,
        private AnaaEdition $editions, private ImageUpload $images
    ) {}

    public static function make(): self {
        $db = Database::connection();

        return self::$instance ??= new self(new AnaaEntry($db), new AnaaEntryEligibility($db), new AnaaEdition($db),
            new ImageUpload('anaa', self::IMAGE_MAX_BYTES));
    }

    // =========================================================================
    // Reading
    // =========================================================================
    /** $editionId adds each entry's eligibility in that edition and enables the status filter. */
    public function search(array $query, ?int $editionId): array {
        $filters = [];
        $errors = [];
        $q = is_string($query['q'] ?? null) ? Input::clean($query['q']) : '';

        if (mb_strlen($q) > 100) {
            $errors['q'] = 'Search is too long.';
        } elseif ($q !== '') {
            $filters['q'] = $q;
        }

        $type = $query['entry_type'] ?? '';

        if ($type !== '' && $type !== null) {
            in_array($type, Vocabulary::ENTRY_TYPES, true)
                ? $filters['entry_type'] = $type : $errors['entry_type'] = 'Unknown entry type.';
        }

        $parent = $query['parent_id'] ?? '';

        if ($parent !== '' && $parent !== null) {
            ($id = Input::intIn($parent, 1, 999999999)) !== null
                ? $filters['parent_id'] = $id : $errors['parent_id'] = 'Invalid anime.';
        }

        $status = $query['status'] ?? '';

        if ($status !== '' && $status !== null) {
            if (!in_array($status, ['eligible', 'ineligible', 'unset'], true) || $editionId === null) {
                $errors['status'] = 'Unknown status.';
            } else {
                $filters['status'] = $status;
            }
        }

        $filters['include_archived'] = Input::bool($query['include_archived'] ?? false) === true;

        if ($errors !== []) {
            return Result::fail('Please fix the filters.', 422, $errors);
        }

        $offset = max(0, (int) ($query['offset'] ?? 0));
        $limit = min(self::LIST_LIMIT, max(1, (int) ($query['limit'] ?? 25)));
        $rows = $this->entries->search($filters, $editionId ?? 0, $offset, $limit);
        $total = $this->entries->count($filters, $editionId ?? 0);

        return Result::ok([
            'items' => array_map([$this, 'present'], $rows),
            'total' => $total,
            'has_more' => $offset + count($rows) < $total,
        ]);
    }

    public function get(int $id, ?int $editionId): array {
        $row = $this->entries->findForEdition($id, $editionId ?? 0);

        return $row === null ? Result::fail('Entry not found.', 404) : Result::ok(['entry' => $this->present($row)]);
    }

    // =========================================================================
    // Entries
    // =========================================================================
    public function create(array $input, array $files, array $user): array {
        return Result::run(function () use ($input, $files, $user): array {
            Guard::staff($user);
            $upload = null;

            try {
                return Database::transaction(function () use (&$upload, $input, $files, $user): array {
                    [$values, $errors] = $this->validate($input, null);

                    if ($this->images->hasUpload($files, 'image')
                        && ($imageError = $this->images->inspect($files['image'])) !== null
                    ) {
                        $errors['image'] = $imageError;
                    }

                    $parentId = $values['parent_entry_id'] ?? null;

                    if (!isset($errors['parent_entry_id']) && $parentId !== null) {
                        $parent = $this->entries->find((int) $parentId);

                        if ($parent === null || $parent['entry_type'] !== 'anime' || $parent['archived_at'] !== null) {
                            $errors['parent_entry_id'] = 'Choose an existing anime.';
                        }
                    }

                    if ($errors === [] && $this->entries->findIdentity($values['entry_type'], (int) ($parentId ?? 0),
                        Vocabulary::titleKey($values['title'])) !== null
                    ) {
                        $errors['title'] = 'An entry with this title already exists. Reuse it instead of adding a duplicate.';
                    }

                    if ($errors !== []) {
                        throw new AwardsException('Please fix the highlighted fields.', 422, $errors);
                    }

                    if ($this->images->hasUpload($files, 'image')) {
                        $upload = $this->images->store($files['image']);

                        if ($upload === null) {
                            throw new AwardsException('Please fix the highlighted fields.', 422,
                                ['image' => 'Unable to save the image. Please try again.']);
                        }
                    }

                    try {
                        $id = $this->entries->create([
                            'entry_type' => $values['entry_type'],
                            'parent_entry_id' => $parentId,
                            'parent_scope' => (int) ($parentId ?? 0),
                            'title' => $values['title'],
                            'title_key' => Vocabulary::titleKey($values['title']),
                            'release_date' => $values['release_date'] ?? null,
                            'image' => $upload['publicPath'] ?? null,
                            'description' => $values['description'] ?? null,
                            'attributes' => $this->encodeAttributes($values['attributes'] ?? []),
                            'created_by' => (int) $user['id'],
                        ]);
                    } catch (\PDOException $e) {
                        throw self::isDuplicate($e) ? new AwardsException('Please fix the highlighted fields.', 422,
                            ['title' => 'An entry with this title already exists. Reuse it instead of adding a duplicate.']) : $e;
                    }

                    AuditService::record('anaa.entry.created', 'anaa_entry', (string) $id, 'success',
                        ['entry_type' => $values['entry_type'], 'title' => $values['title']],
                        AuditService::actorFrom($user));

                    return Result::ok(['entry' => $this->present($this->entries->findForEdition($id, 0))], 'Entry created.');
                });
            } catch (\Throwable $e) {
                $this->images->delete($upload['publicPath'] ?? null);
                throw $e;
            }
        });
    }

    public function update(int $id, array $input, array $files, array $user): array {
        return Result::run(function () use ($id, $input, $files, $user): array {
            Guard::staff($user);
            $upload = null;
            $obsolete = null;

            try {
                $result = Database::transaction(function () use (&$upload, &$obsolete, $id, $input, $files, $user): array {
                    $entry = $this->entries->find($id, true);

                    if ($entry === null) {
                        throw new AwardsException('Entry not found.', 404);
                    }

                    [$values, $errors] = $this->validate($input, $entry);
                    $updates = [];
                    $changed = [];

                    if (isset($values['title']) && $values['title'] !== $entry['title']) {
                        $updates['title'] = $values['title'];
                        $changed[] = 'title';
                    }

                    if (array_key_exists('parent_entry_id', $values)
                        && (int) ($values['parent_entry_id'] ?? 0) !== (int) ($entry['parent_entry_id'] ?? 0)
                    ) {
                        if ($this->entries->hasEligibility($id)) {
                            $errors['parent_entry_id'] = 'The linked anime cannot change once the entry has been used in an edition.';
                        } else {
                            $parent = $this->entries->find((int) $values['parent_entry_id']);

                            if ($parent === null || $parent['entry_type'] !== 'anime' || $parent['archived_at'] !== null) {
                                $errors['parent_entry_id'] = 'Choose an existing anime.';
                            } else {
                                $updates['parent_entry_id'] = (int) $values['parent_entry_id'];
                                $updates['parent_scope'] = (int) $values['parent_entry_id'];
                                $changed[] = 'parent_entry_id';
                            }
                        }
                    }

                    foreach (['release_date', 'description'] as $key) {
                        if (array_key_exists($key, $values) && (string) ($values[$key] ?? '') !== (string) ($entry[$key] ?? '')) {
                            $updates[$key] = $values[$key];
                            $changed[] = $key;
                        }
                    }

                    if (array_key_exists('attributes', $values)) {
                        $encoded = $this->encodeAttributes($values['attributes']);

                        if ((string) ($encoded ?? '') !== (string) ($entry['attributes'] ?? '')) {
                            $updates['attributes'] = $encoded;
                            $changed[] = 'attributes';
                        }
                    }

                    if (isset($updates['title']) || isset($updates['parent_scope'])) {
                        $title = (string) ($updates['title'] ?? $entry['title']);
                        $scope = (int) ($updates['parent_scope'] ?? $entry['parent_scope']);
                        $key = Vocabulary::titleKey($title);
                        $other = $this->entries->findIdentity((string) $entry['entry_type'], $scope, $key);

                        if ($other !== null && (int) $other['id'] !== $id) {
                            $errors['title'] = 'An entry with this title already exists.';
                        }

                        $updates['title_key'] = $key;
                    }

                    if ($this->images->hasUpload($files, 'image')
                        && ($imageError = $this->images->inspect($files['image'])) !== null
                    ) {
                        $errors['image'] = $imageError;
                    }

                    if ($errors !== []) {
                        throw new AwardsException('Please fix the highlighted fields.', 422, $errors);
                    }

                    if ($this->images->hasUpload($files, 'image')) {
                        $upload = $this->images->store($files['image']);

                        if ($upload === null) {
                            throw new AwardsException('Please fix the highlighted fields.', 422,
                                ['image' => 'Unable to save the image. Please try again.']);
                        }

                        $updates['image'] = $upload['publicPath'];
                        $obsolete = $entry['image'];
                        $changed[] = 'image';
                    } elseif (in_array($input['remove_image'] ?? null, ['1', 1, true], true) && $entry['image'] !== null) {
                        $updates['image'] = null;
                        $obsolete = $entry['image'];
                        $changed[] = 'image';
                    }

                    if ($changed === []) {
                        return Result::ok(['entry' => $this->present($this->entries->findForEdition($id, 0))], 'No changes to save.');
                    }

                    try {
                        $this->entries->update($id, $updates);
                    } catch (\PDOException $e) {
                        throw self::isDuplicate($e) ? new AwardsException('Please fix the highlighted fields.', 422,
                            ['title' => 'An entry with this title already exists.']) : $e;
                    }

                    AuditService::record('anaa.entry.updated', 'anaa_entry', (string) $id, 'success',
                        ['entry_type' => (string) $entry['entry_type'], 'changed' => $changed],
                        AuditService::actorFrom($user));

                    return Result::ok(['entry' => $this->present($this->entries->findForEdition($id, 0))], 'Entry updated.');
                });
            } catch (\Throwable $e) {
                $this->images->delete($upload['publicPath'] ?? null);
                throw $e;
            }

            $this->deleteUnused($obsolete);
            return $result;
        });
    }

    /** Archived entries drop out of pickers and cannot newly become eligible. Existing editions keep them. */
    public function setArchived(int $id, bool $archived, array $user): array {
        return Result::run(function () use ($id, $archived, $user): array {
            Guard::staff($user);

            return Database::transaction(function () use ($id, $archived, $user): array {
                $entry = $this->entries->find($id, true);

                if ($entry === null) {
                    throw new AwardsException('Entry not found.', 404);
                }

                if (($entry['archived_at'] !== null) === $archived) {
                    return Result::ok(['entry' => $this->present($this->entries->findForEdition($id, 0))], 'No changes to save.');
                }

                $this->entries->update($id, ['archived_at' => $archived
                    ? DailyWindow::now()->format(DailyWindow::DATETIME_FORMAT) : null]);

                AuditService::record($archived ? 'anaa.entry.archived' : 'anaa.entry.restored', 'anaa_entry',
                    (string) $id, 'success', ['entry_type' => (string) $entry['entry_type'], 'title' => (string) $entry['title']],
                    AuditService::actorFrom($user));

                return Result::ok(['entry' => $this->present($this->entries->findForEdition($id, 0))],
                    $archived ? 'Entry archived.' : 'Entry restored.');
            });
        });
    }

    // =========================================================================
    // Eligibility
    // =========================================================================
    public function setEligibility(int $editionId, int $entryId, array $input, array $user): array {
        return Result::run(function () use ($editionId, $entryId, $input, $user): array {
            Guard::staff($user);
            $eligible = Input::bool($input['eligible'] ?? null);
            $isNew = Input::bool($input['is_new'] ?? false);
            $errors = [];
            $note = null;

            if ($eligible === null) {
                $errors['eligible'] = 'Choose eligible or not eligible.';
            }

            if ($isNew === null) {
                $errors['is_new'] = 'Choose yes or no.';
            }

            if (isset($input['note']) && $input['note'] !== '') {
                $note = is_string($input['note']) ? Input::clean($input['note']) : null;

                if ($note === null || mb_strlen($note) > 255) {
                    $errors['note'] = 'Note must be text of 255 characters or fewer.';
                }
            }

            if ($errors !== []) {
                throw new AwardsException('Please fix the highlighted fields.', 422, $errors);
            }

            return Database::transaction(function () use ($editionId, $entryId, $eligible, $isNew, $note, $user): array {
                $edition = $this->lockEditableEdition($editionId);
                $entry = $this->entries->find($entryId, true);

                if ($entry === null) {
                    throw new AwardsException('Entry not found.', 404);
                }

                if ($eligible) {
                    $problem = $this->eligibilityProblem($edition, $entry,
                        fn (int $parentId): bool => $this->parentEligible($editionId, $parentId));

                    if ($problem !== null) {
                        throw new AwardsException($problem, 422, ['eligible' => $problem]);
                    }
                }

                $cascaded = $this->writeEligibility($edition, $entry, $eligible, $isNew === true, $note, $user);
                AuditService::record('anaa.eligibility.updated', 'anaa_edition', (string) $editionId, 'success', [
                    'award_year' => (int) $edition['award_year'], 'entry_id' => $entryId,
                    'eligible' => $eligible, 'is_new' => $eligible && $entry['entry_type'] === 'anime' && $isNew === true,
                    'cascaded' => $cascaded,
                ], AuditService::actorFrom($user));

                return Result::ok([
                    'entry' => $this->present($this->entries->findForEdition($entryId, $editionId)),
                    'cascaded' => $cascaded,
                ], 'Eligibility saved.');
            });
        });
    }

    /**
     * All or nothing. Every entry is checked first (an anime in the same batch counts as eligible for
     * its children), and nothing is written unless every entry passes.
     */
    public function setEligibilityBulk(int $editionId, mixed $ids, mixed $eligibleInput, array $user): array {
        return Result::run(function () use ($editionId, $ids, $eligibleInput, $user): array {
            Guard::staff($user);
            $eligible = Input::bool($eligibleInput);
            $list = [];

            foreach (is_array($ids) ? $ids : [] as $value) {
                $number = Input::intIn($value, 1, 999999999);

                if ($number !== null) {
                    $list[$number] = $number;
                }
            }

            if ($eligible === null) {
                throw new AwardsException('Choose eligible or not eligible.', 422, ['eligible' => 'Choose eligible or not eligible.']);
            }

            if ($list === [] || count($list) > self::MAX_BULK) {
                throw new AwardsException('Select between 1 and ' . self::MAX_BULK . ' entries.', 422);
            }

            return Database::transaction(function () use ($editionId, $list, $eligible, $user): array {
                $edition = $this->lockEditableEdition($editionId);
                $entries = [];
                $errors = [];

                foreach ($list as $id) {
                    $entry = $this->entries->find($id, true);
                    $entry === null ? $errors[(string) $id] = 'Entry not found.' : $entries[] = $entry;
                }

                usort($entries, static fn (array $a, array $b): int
                    => ($a['entry_type'] !== 'anime') <=> ($b['entry_type'] !== 'anime'));

                $pending = [];

                foreach ($entries as $entry) {
                    if ($eligible) {
                        $problem = $this->eligibilityProblem($edition, $entry,
                            fn (int $parentId): bool => array_key_exists($parentId, $pending)
                                ? $pending[$parentId] : $this->parentEligible($editionId, $parentId));

                        if ($problem !== null) {
                            $errors[(string) $entry['id']] = $problem;
                            continue;
                        }
                    }

                    $pending[(int) $entry['id']] = $eligible;
                }

                if ($errors !== []) {
                    throw new AwardsException('Some entries could not be updated. Nothing was changed.', 422, $errors);
                }

                $cascaded = 0;

                foreach ($entries as $entry) {
                    $cascaded += $this->writeEligibility($edition, $entry, $eligible, false, null, $user);
                }

                AuditService::record('anaa.eligibility.bulk_updated', 'anaa_edition', (string) $editionId, 'success', [
                    'award_year' => (int) $edition['award_year'], 'eligible' => $eligible,
                    'count' => count($entries), 'cascaded' => $cascaded,
                ], AuditService::actorFrom($user));

                return Result::ok(['updated' => count($entries), 'cascaded' => $cascaded], 'Eligibility saved.');
            });
        });
    }

    // =========================================================================
    // Presentation
    // =========================================================================
    public function present(array $row): array {
        $attributes = json_decode((string) ($row['attributes'] ?? ''), true);
        $hasEligibility = array_key_exists('is_eligible', $row) && $row['is_eligible'] !== null;

        return [
            'id' => (int) $row['id'],
            'entry_type' => (string) $row['entry_type'],
            'parent_id' => $row['parent_entry_id'] === null ? null : (int) $row['parent_entry_id'],
            'parent_title' => $row['parent_title'] ?? null,
            'title' => (string) $row['title'],
            'release_date' => $row['release_date'],
            'image' => $row['image'],
            'image_url' => AnnouncementService::resolveImageUrl($row['image']),
            'description' => $row['description'],
            'attributes' => is_array($attributes) ? $attributes : [],
            'archived' => $row['archived_at'] !== null,
            'eligibility' => $hasEligibility ? [
                'eligible' => (bool) $row['is_eligible'],
                'is_new' => (bool) $row['is_new'],
                'note' => $row['eligibility_note'] ?? null,
            ] : null,
        ];
    }

    // =========================================================================
    // Internals
    // =========================================================================
    private function lockEditableEdition(int $editionId): array {
        $edition = $this->editions->find($editionId, true);

        if ($edition === null) {
            throw new AwardsException('Edition not found.', 404);
        }

        EditionService::assertWritable($edition);

        if ($edition['phase'] !== 'coming_soon') {
            throw new AwardsException('Eligibility can only be changed before nominations open.', 409);
        }

        return $edition;
    }

    private function parentEligible(int $editionId, int $parentId): bool {
        $row = $this->eligibility->find($editionId, $parentId);

        return $row !== null && (int) $row['is_eligible'] === 1;
    }

    /** @param callable(int): bool $parentEligible @return ?string The reason the entry cannot be eligible, or null. */
    private function eligibilityProblem(array $edition, array $entry, callable $parentEligible): ?string {
        if ($entry['archived_at'] !== null) {
            return 'Archived entries cannot be made eligible.';
        }

        if ($entry['entry_type'] !== 'anime') {
            return $parentEligible((int) $entry['parent_entry_id'])
                ? null : 'The anime this belongs to is not eligible in this edition.';
        }

        $start = $edition['eligibility_start'];
        $end = $edition['eligibility_end'];

        if ($start === null || $end === null) {
            return 'Set the eligibility dates on the edition first.';
        }

        if ($entry['release_date'] === null) {
            return 'Add a release date to this anime first.';
        }

        if ((string) $entry['release_date'] < (string) $start || (string) $entry['release_date'] > (string) $end) {
            return "Released outside the eligible period ({$start} to {$end}).";
        }

        return null;
    }

    /** Writes one eligibility row (plus the cascade). Returns how many child entries the cascade changed. */
    private function writeEligibility(array $edition, array $entry, bool $eligible, bool $isNew, ?string $note, array $user): int {
        $editionId = (int) $edition['id'];
        $entryId = (int) $entry['id'];
        $this->eligibility->upsert($editionId, $entryId, $eligible, $eligible && $entry['entry_type'] === 'anime' && $isNew,
            $note, (int) $user['id']);

        return !$eligible && $entry['entry_type'] === 'anime'
            ? $this->eligibility->cascadeIneligible($editionId, $entryId) : 0;
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<string, string>}
     */
    private function validate(array $input, ?array $current): array {
        $values = [];
        $errors = [];
        $creating = $current === null;
        $has = static fn (string $key): bool => array_key_exists($key, $input);

        if ($creating) {
            $type = is_string($input['entry_type'] ?? null) ? trim($input['entry_type']) : '';

            in_array($type, Vocabulary::ENTRY_TYPES, true)
                ? $values['entry_type'] = $type : $errors['entry_type'] = 'Choose an entry type.';
        } elseif ($has('entry_type') && $input['entry_type'] !== $current['entry_type']) {
            $errors['entry_type'] = 'The entry type cannot be changed.';
        }

        $type = $current['entry_type'] ?? ($values['entry_type'] ?? null);

        if ($creating || $has('title')) {
            $title = is_string($input['title'] ?? null) ? Input::clean($input['title']) : '';

            if ($title === '') {
                $errors['title'] = 'Title is required.';
            } elseif (mb_strlen($title) > 200) {
                $errors['title'] = 'Title must be 200 characters or fewer.';
            } else {
                $values['title'] = $title;
            }
        }

        if (($creating || $has('parent_entry_id')) && $type !== null) {
            $raw = $input['parent_entry_id'] ?? null;

            if ($type === 'anime') {
                $raw === null || $raw === ''
                    ? $values['parent_entry_id'] = null : $errors['parent_entry_id'] = 'An anime has no parent.';
            } else {
                $parent = Input::intIn($raw, 1, 999999999);
                $parent === null
                    ? $errors['parent_entry_id'] = 'Choose the anime this belongs to.' : $values['parent_entry_id'] = $parent;
            }
        }

        if ($has('release_date')) {
            $raw = $input['release_date'];

            if ($raw === null || $raw === '') {
                $values['release_date'] = null;
            } elseif (($day = Input::day($raw)) !== null) {
                $values['release_date'] = $day;
            } else {
                $errors['release_date'] = 'Enter a valid date.';
            }
        }

        if ($has('description')) {
            $raw = $input['description'];

            if ($raw === null || $raw === '') {
                $values['description'] = null;
            } elseif (!is_string($raw) || mb_strlen($text = Input::clean($raw, true)) > 2000) {
                $errors['description'] = 'Description must be text of 2000 characters or fewer.';
            } else {
                $values['description'] = $text === '' ? null : $text;
            }
        }

        if (($creating || $has('attributes')) && $type !== null) {
            [$attributes, $attributeErrors] = $this->attributes($type, $input['attributes'] ?? []);
            $attributeErrors === [] ? $values['attributes'] = $attributes : $errors += $attributeErrors;
        }

        return [$values, $errors];
    }

    /** @return array{0: array<string, mixed>, 1: array<string, string>} */
    private function attributes(string $type, mixed $raw): array {
        $errors = [];
        $in = is_array($raw) && !array_is_list($raw) ? $raw : [];

        $text = function (string $key, int $max) use ($in, &$errors): ?string {
            $value = $in[$key] ?? null;

            if ($value === null || $value === '') {
                return null;
            }

            if (!is_string($value) || mb_strlen($clean = Input::clean($value)) > $max) {
                $errors['attributes'] = ucfirst($key) . " must be text of {$max} characters or fewer.";
                return null;
            }

            return $clean === '' ? null : $clean;
        };

        $choice = function (string $key, array $allowed, bool $required) use ($in, &$errors): ?string {
            $value = $in[$key] ?? null;

            if ($value === null || $value === '') {
                $required && $errors['attributes'] = ucfirst($key) . ' is required.';
                return null;
            }

            if (!is_string($value) || !in_array($value, $allowed, true)) {
                $errors['attributes'] = "Choose a valid {$key}.";
                return null;
            }

            return $value;
        };

        $out = [];

        switch ($type) {
            case 'anime':
                $out['studio'] = $text('studio', 100);
                $out['format'] = $choice('format', Vocabulary::ANIME_FORMATS, false);
                $genres = [];
                $list = $in['genres'] ?? [];

                if (!is_array($list) || ($list !== [] && !array_is_list($list))) {
                    $errors['attributes'] = 'Genres must be a list.';
                } else {
                    foreach ($list as $genre) {
                        if (!is_string($genre) || mb_strlen($clean = Input::clean($genre)) > 30) {
                            $errors['attributes'] = 'Each genre must be text of 30 characters or fewer.';
                            break;
                        }

                        if ($clean !== '' && !isset($genres[mb_strtolower($clean)])) {
                            $genres[mb_strtolower($clean)] = $clean;
                        }
                    }

                    count($genres) > 8 && $errors['attributes'] = 'Use at most 8 genres.';
                }

                $out['genres'] = array_values($genres);
                break;

            case 'character':
                $out['gender'] = $choice('gender', Vocabulary::GENDERS, true);
                $out['role'] = $choice('role', Vocabulary::ROLES, true);
                break;

            case 'openingEnding':
                $out['kind'] = $choice('kind', Vocabulary::OE_KINDS, true);
                $out['artist'] = $text('artist', 100);
                break;

            case 'fight':
                $out['kind'] = $choice('kind', Vocabulary::FIGHT_KINDS, true);
                break;
        }

        return [array_filter($out, static fn (mixed $v): bool => $v !== null && $v !== []), $errors];
    }

    private function encodeAttributes(array $attributes): ?string {
        return $attributes === [] ? null
            : json_encode($attributes, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /** Removes a replaced entry image unless anything in the awards still points at it. If unsure, the file is kept. */
    private function deleteUnused(?string $path): void {
        if (!$this->images->owns($path)) {
            return;
        }

        try {
            if ((new AnaaImageReferences(Database::connection()))->exists($path)) {
                return;
            }
        } catch (\Throwable $e) {
            Logger::error($e);

            return;
        }

        $this->images->delete($path);
    }

    private static function isDuplicate(\PDOException $e): bool {
        return (int) ($e->errorInfo[1] ?? 0) === 1062;
    }
}