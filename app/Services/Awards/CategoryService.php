<?php
declare(strict_types=1);

namespace App\Services\Awards;

use App\Database\Database;
use App\Models\AnaaCategory;
use App\Models\AnaaEdition;
use App\Services\AnnouncementService;
use App\Services\AuditService;
use App\Support\ImageUpload;

/**
 * Categories of one edition. Every mutation locks the edition row first (then the category), so it
 * is serialised with phase transitions. Structure (create, delete, slug, filter, shortlist limit,
 * active flag) is fixed once nominations open; the official limit stays editable until voting.
 */
final class CategoryService {
    private const IMAGE_MAX_BYTES = 5 * 1024 * 1024;
    private const LOCKED_AFTER_START = ['slug', 'filter', 'shortlist_limit', 'is_active'];
    private const COLUMN = ['filter' => 'filter_json'];

    private static ?self $instance = null;

    public function __construct(private AnaaEdition $editions, private AnaaCategory $categories,
        private ImageUpload $images
    ) {}

    public static function make(): self {
        $db = Database::connection();

        return self::$instance ??= new self(new AnaaEdition($db), new AnaaCategory($db),
            new ImageUpload('anaa', self::IMAGE_MAX_BYTES));
    }

    public function list(int $editionId): array {
        $edition = $this->editions->find($editionId);

        if ($edition === null) {
            return Result::fail('Edition not found.', 404);
        }

        return Result::ok(['items' => array_map(
            fn (array $row): array => $this->present($row, $edition),
            $this->categories->forEdition($editionId)
        )]);
    }

    public function create(int $editionId, array $input, array $files, array $user): array {
        return Result::run(function () use ($editionId, $input, $files, $user): array {
            Guard::staff($user);
            $upload = null;

            try {
                return Database::transaction(function () use (&$upload, $editionId, $input, $files, $user): array {
                    $edition = $this->editions->find($editionId, true);

                    if ($edition === null) {
                        throw new AwardsException('Edition not found.', 404);
                    }

                    EditionService::assertWritable($edition);

                    if ($edition['phase'] !== 'coming_soon') {
                        throw new AwardsException('Categories can only be added before nominations open.', 409);
                    }

                    [$values, $errors] = $this->validate($input, null, $edition);

                    if ($this->images->hasUpload($files, 'image')
                        && ($imageError = $this->images->inspect($files['image'])) !== null
                    ) {
                        $errors['image'] = $imageError;
                    }

                    if (!isset($errors['slug']) && isset($values['slug'])
                        && $this->categories->findBySlug($editionId, $values['slug']) !== null
                    ) {
                        $errors['slug'] = 'A category with this slug already exists.';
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
                        $id = $this->categories->create([
                            'edition_id' => $editionId,
                            'slug' => $values['slug'],
                            'name' => $values['name'],
                            'blurb' => $values['blurb'],
                            'description' => $values['description'],
                            'entry_type' => $values['entry_type'],
                            'filter_json' => $this->columnValue('filter', $values['filter']),
                            'accent' => $values['accent'],
                            'image' => $upload['publicPath'] ?? null,
                            'featured' => $values['featured'] ? 1 : 0,
                            'is_active' => $values['is_active'] ? 1 : 0,
                            'position' => $this->categories->nextPosition($editionId),
                            'shortlist_limit' => $values['shortlist_limit'],
                            'official_limit' => $values['official_limit'],
                        ]);
                    } catch (\PDOException $e) {
                        throw self::isDuplicate($e) ? new AwardsException('Please fix the highlighted fields.', 422,
                            ['slug' => 'A category with this slug already exists.']) : $e;
                    }

                    AuditService::record('anaa.category.created', 'anaa_category', (string) $id, 'success',
                        ['award_year' => (int) $edition['award_year'], 'slug' => $values['slug']],
                        AuditService::actorFrom($user));

                    return Result::ok(['category' => $this->present($this->categories->find($id), $edition)],
                        'Category created.');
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
                    $probe = $this->categories->find($id);

                    if ($probe === null) {
                        throw new AwardsException('Category not found.', 404);
                    }

                    $edition = $this->editions->find((int) $probe['edition_id'], true);
                    $category = $this->categories->find($id, true);

                    if ($edition === null || $category === null) {
                        throw new AwardsException('Category not found.', 404);
                    }

                    EditionService::assertWritable($edition);
                    [$values, $errors] = $this->validate($input, $category, $edition);
                    $started = $edition['phase'] !== 'coming_soon';
                    $updates = [];
                    $changed = [];

                    foreach ($values as $key => $value) {
                        $column = self::COLUMN[$key] ?? $key;
                        $new = $this->columnValue($key, $value);

                        if ((string) ($new ?? '') === (string) ($category[$column] ?? '')) {
                            continue;
                        }

                        if ($started && in_array($key, self::LOCKED_AFTER_START, true)) {
                            $errors[$key] = 'This setting is locked once nominations have opened.';
                            continue;
                        }

                        if ($key === 'official_limit' && $edition['phase'] === 'voting') {
                            $errors[$key] = 'This setting is locked once voting begins.';
                            continue;
                        }

                        $updates[$column] = $new;
                        $changed[] = $key;
                    }

                    if (isset($updates['slug']) && !isset($errors['slug'])
                        && $this->categories->findBySlug((int) $edition['id'], (string) $updates['slug']) !== null
                    ) {
                        $errors['slug'] = 'A category with this slug already exists.';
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
                        $obsolete = $category['image'];
                        $changed[] = 'image';
                    } elseif (in_array($input['remove_image'] ?? null, ['1', 1, true], true) && $category['image'] !== null) {
                        $updates['image'] = null;
                        $obsolete = $category['image'];
                        $changed[] = 'image';
                    }

                    if ($changed === []) {
                        return Result::ok(['category' => $this->present($category, $edition)], 'No changes to save.');
                    }

                    try {
                        $this->categories->update($id, $updates);
                    } catch (\PDOException $e) {
                        throw self::isDuplicate($e) ? new AwardsException('Please fix the highlighted fields.', 422,
                            ['slug' => 'A category with this slug already exists.']) : $e;
                    }

                    AuditService::record('anaa.category.updated', 'anaa_category', (string) $id, 'success', [
                        'award_year' => (int) $edition['award_year'],
                        'slug' => (string) ($updates['slug'] ?? $category['slug']),
                        'changed' => $changed,
                    ], AuditService::actorFrom($user));

                    return Result::ok(['category' => $this->present($this->categories->find($id), $edition)],
                        'Category updated.');
                });
            } catch (\Throwable $e) {
                $this->images->delete($upload['publicPath'] ?? null);
                throw $e;
            }

            $this->images->delete($obsolete); // after the commit; only files ImageUpload created are removed

            return $result;
        });
    }

    /** Only before nominations open. The foreign keys added in later stages make "in use" a hard database refusal. */
    public function delete(int $id, array $user): array {
        return Result::run(function () use ($id, $user): array {
            Guard::staff($user);
            $image = null;

            $result = Database::transaction(function () use (&$image, $id, $user): array {
                $probe = $this->categories->find($id);

                if ($probe === null) {
                    throw new AwardsException('Category not found.', 404);
                }

                $edition = $this->editions->find((int) $probe['edition_id'], true);
                $category = $this->categories->find($id, true);

                if ($edition === null || $category === null) {
                    throw new AwardsException('Category not found.', 404);
                }

                EditionService::assertWritable($edition);

                if ($edition['phase'] !== 'coming_soon') {
                    throw new AwardsException('Categories cannot be deleted once nominations have opened.', 409);
                }

                try {
                    $this->categories->delete($id);
                } catch (\PDOException $e) {
                    throw ($e->errorInfo[0] ?? '') === '23000'
                        ? new AwardsException('This category is in use and cannot be deleted.', 409) : $e;
                }

                $image = $category['image'];
                AuditService::record('anaa.category.deleted', 'anaa_category', (string) $id, 'success',
                    ['award_year' => (int) $edition['award_year'], 'slug' => (string) $category['slug']],
                    AuditService::actorFrom($user));

                return Result::ok([], 'Category deleted.');
            });

            $this->images->delete($image);

            return $result;
        });
    }

    /** $ids must be exactly the edition's categories in the new order. */
    public function reorder(int $editionId, mixed $ids, array $user): array {
        return Result::run(function () use ($editionId, $ids, $user): array {
            Guard::staff($user);
            $order = [];

            foreach (is_array($ids) ? $ids : [] as $value) {
                $number = Input::intIn($value, 1, 999999999);

                if ($number === null || isset($order[$number])) {
                    throw new AwardsException('The category list is invalid.', 422);
                }

                $order[$number] = $number;
            }

            return Database::transaction(function () use ($editionId, $order, $user): array {
                $edition = $this->editions->find($editionId, true);

                if ($edition === null) {
                    throw new AwardsException('Edition not found.', 404);
                }

                EditionService::assertWritable($edition);
                $existing = array_map('intval', array_column($this->categories->forEdition($editionId), 'id'));
                $given = array_values($order);
                sort($existing);
                sort($given);

                if ($existing !== $given) {
                    throw new AwardsException('The category list is out of date. Refresh and try again.', 409);
                }

                $this->categories->setPositions($editionId, array_values($order));
                AuditService::record('anaa.category.reordered', 'anaa_edition', (string) $editionId, 'success',
                    ['award_year' => (int) $edition['award_year'], 'count' => count($order)],
                    AuditService::actorFrom($user));

                return Result::ok([], 'Order saved.');
            });
        });
    }

    // =========================================================================
    // Presentation
    // =========================================================================
    public function present(array $row, array $edition): array {
        $filter = $row['filter_json'] === null ? null : json_decode((string) $row['filter_json'], true);
        $shortlist = $row['shortlist_limit'] === null ? null : (int) $row['shortlist_limit'];
        $official = $row['official_limit'] === null ? null : (int) $row['official_limit'];

        return [
            'id' => (int) $row['id'],
            'edition_id' => (int) $row['edition_id'],
            'slug' => (string) $row['slug'],
            'name' => (string) $row['name'],
            'blurb' => (string) $row['blurb'],
            'description' => (string) $row['description'],
            'entry_type' => (string) $row['entry_type'],
            'filter' => is_array($filter) ? $filter : null,
            'accent' => (string) $row['accent'],
            'image' => $row['image'],
            'image_url' => AnnouncementService::resolveImageUrl($row['image']),
            'featured' => (bool) $row['featured'],
            'is_active' => (bool) $row['is_active'],
            'position' => (int) $row['position'],
            'shortlist_limit' => $shortlist,
            'official_limit' => $official,
            'effective_shortlist_limit' => $shortlist ?? (int) $edition['default_shortlist_size'],
            'effective_official_limit' => $official ?? (int) $edition['default_official_limit'],
        ];
    }

    // =========================================================================
    // Internals
    // =========================================================================
    /**
     * Validates the keys present in $input (every field on create). Cross-field rules use the
     * stored row for keys that were not sent.
     *
     * @return array{0: array<string, mixed>, 1: array<string, string>}
     */
    private function validate(array $input, ?array $current, array $edition): array {
        $values = [];
        $errors = [];
        $creating = $current === null;
        $has = static fn (string $key): bool => array_key_exists($key, $input);

        if ($creating || $has('name')) {
            $name = is_string($input['name'] ?? null) ? Input::clean($input['name']) : '';

            if ($name === '') {
                $errors['name'] = 'Category name is required.';
            } elseif (mb_strlen($name) < 2 || mb_strlen($name) > 80) {
                $errors['name'] = 'Name must be between 2 and 80 characters.';
            } else {
                $values['name'] = $name;
            }
        }

        if ($creating) {
            $type = is_string($input['entry_type'] ?? null) ? trim($input['entry_type']) : '';

            in_array($type, Vocabulary::ENTRY_TYPES, true)
                ? $values['entry_type'] = $type : $errors['entry_type'] = 'Choose an entry type.';
        } elseif ($has('entry_type') && $input['entry_type'] !== $current['entry_type']) {
            $errors['entry_type'] = 'The entry type cannot be changed.';
        }

        $type = $current['entry_type'] ?? ($values['entry_type'] ?? null);
        $rawSlug = $input['slug'] ?? null;
        $slug = null;

        if (is_string($rawSlug) && trim($rawSlug) !== '') {
            $slug = strtolower(trim($rawSlug));
        } elseif ($creating) {
            $slug = Vocabulary::slugify($values['name'] ?? '');
        }

        if ($slug !== null) {
            if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) || strlen($slug) < 3 || strlen($slug) > 60) {
                $errors['slug'] = 'Use 3 to 60 lowercase letters, numbers and hyphens.';
            } else {
                $values['slug'] = $slug;
            }
        }

        foreach (['blurb' => 200, 'description' => 255] as $key => $max) {
            if (!$creating && !$has($key)) {
                continue;
            }

            $raw = $input[$key] ?? '';
            $text = is_string($raw) ? Input::clean($raw) : null;

            if ($text === null) {
                $errors[$key] = ucfirst($key) . ' must be text.';
            } elseif (mb_strlen($text) > $max) {
                $errors[$key] = ucfirst($key) . " must be {$max} characters or fewer.";
            } else {
                $values[$key] = $text;
            }
        }

        if ($has('filter')) {
            if ($type !== null) {
                [$filter, $filterError] = $this->normalizeFilter($input['filter'], $type);
                $filterError === null ? $values['filter'] = $filter : $errors['filter'] = $filterError;
            }
        } elseif ($creating) {
            $values['filter'] = null;
        }

        if ($creating || $has('accent')) {
            $accent = $has('accent') ? ($input['accent'] ?? null) : 'gold';

            is_string($accent) && in_array($accent, Vocabulary::ACCENTS, true)
                ? $values['accent'] = $accent : $errors['accent'] = 'Choose an accent.';
        }

        foreach (['featured' => false, 'is_active' => true] as $key => $default) {
            if ($has($key)) {
                $flag = Input::bool($input[$key]);
                $flag === null ? $errors[$key] = 'Choose yes or no.' : $values[$key] = $flag;
            } elseif ($creating) {
                $values[$key] = $default;
            }
        }

        foreach (['shortlist_limit' => [1, 200], 'official_limit' => [1, 50]] as $key => [$min, $max]) {
            if (!$has($key)) {
                if ($creating) {
                    $values[$key] = null;
                }

                continue;
            }

            if ($input[$key] === null || $input[$key] === '') {
                $values[$key] = null;
                continue;
            }

            $number = Input::intIn($input[$key], $min, $max);
            $number === null ? $errors[$key] = "Enter a number between {$min} and {$max}." : $values[$key] = $number;
        }

        $merged = $values + ($current ?? []);
        $shortlist = $merged['shortlist_limit'] ?? $edition['default_shortlist_size'];
        $official = $merged['official_limit'] ?? $edition['default_official_limit'];

        if (!isset($errors['shortlist_limit']) && !isset($errors['official_limit'])
            && (int) $official > (int) $shortlist
        ) {
            $errors['official_limit'] = 'Official nominees cannot exceed the shortlist size.';
        }

        return [$values, $errors];
    }

    /** @return array{0: ?array<string, mixed>, 1: ?string} */
    private function normalizeFilter(mixed $raw, string $type): array {
        if ($raw === null || $raw === '' || $raw === []) {
            return [null, null];
        }

        if (!is_array($raw) || array_is_list($raw)) {
            return [null, 'Filter must be a set of options.'];
        }

        $allowed = Vocabulary::FILTERS[$type] ?? [];
        $out = [];

        foreach ($raw as $key => $value) {
            if (!is_string($key) || !isset($allowed[$key])) {
                return [null, 'That filter option does not apply to this entry type.'];
            }

            if ($allowed[$key] === 'bool') {
                $flag = Input::bool($value);

                if ($flag === null) {
                    return [null, "Invalid value for {$key}."];
                }

                $out[$key] = $flag;
            } else {
                if (!is_string($value) || !in_array($value, $allowed[$key], true)) {
                    return [null, "Invalid value for {$key}."];
                }

                $out[$key] = $value;
            }
        }

        ksort($out);

        return [$out, null];
    }

    /** Normalises a validated value to what is stored (and compared against the stored column). */
    private function columnValue(string $key, mixed $value): mixed {
        return match ($key) {
            'filter' => $value === null ? null : json_encode($value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'featured', 'is_active' => $value ? 1 : 0,
            default => $value,
        };
    }

    private static function isDuplicate(\PDOException $e): bool {
        return (int) ($e->errorInfo[1] ?? 0) === 1062;
    }
}