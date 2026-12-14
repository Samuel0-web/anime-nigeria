<?php
declare(strict_types=1);

namespace App\Services\Anca;

use App\Database\Database;
use App\Models\AncaCategory;
use App\Models\AncaEdition;
use App\Services\AuditService;
use App\Services\Awards\AwardsException;
use App\Services\Awards\Input;
use App\Services\Awards\Result;
use App\Services\Awards\Vocabulary;

/**
 * Categories of one ANCA edition. Every mutation locks the edition row first. Create and delete are only possible
 * in Coming Soon. The slug, the nominee eligibility rule and the active flag lock once nominations open, so an
 * administrator cannot change who can be nominated halfway through. Name, text and accent stay editable until winners.
 */
final class AncaCategoryService {
    public const ELIGIBILITY = [
        'all_members' => 'All eligible members',
        'staff' => 'Administrators and moderators',
    ];

    private const LOCKED_AFTER_START = ['slug', 'eligibility', 'is_active'];

    private static ?self $instance = null;

    public function __construct(private AncaEdition $editions, private AncaCategory $categories) {}

    public static function make(): self {
        $db = Database::connection();

        return self::$instance ??= new self(new AncaEdition($db), new AncaCategory($db));
    }

    public function list(int $editionId): array {
        if ($this->editions->find($editionId) === null) {
            return Result::fail('Edition not found.', 404);
        }

        return Result::ok(['items' => array_map([self::class, 'present'], $this->categories->forEdition($editionId))]);
    }

    public function create(int $editionId, array $input, array $user): array {
        return Result::run(function () use ($editionId, $input, $user): array {
            AncaAccess::require($user, AncaAccess::SETUP);

            return Database::transaction(function () use ($editionId, $input, $user): array {
                $edition = $this->editions->find($editionId, true);

                if ($edition === null) {
                    throw new AwardsException('Edition not found.', 404);
                }

                AncaEditionService::assertWritable($edition);

                if ($edition['phase'] !== 'coming_soon') {
                    throw new AwardsException('Categories can only be added before nominations open.', 409);
                }

                [$values, $errors] = $this->validate($input, null);

                if (!isset($errors['slug']) && isset($values['slug'])
                    && $this->categories->findBySlug($editionId, $values['slug']) !== null
                ) {
                    $errors['slug'] = 'A category with this slug already exists.';
                }

                if ($errors !== []) {
                    throw new AwardsException('Please fix the highlighted fields.', 422, $errors);
                }

                try {
                    $id = $this->categories->create($values + [
                        'edition_id' => $editionId,
                        'position' => $this->categories->nextPosition($editionId),
                    ]);
                } catch (\PDOException $e) {
                    throw self::isDuplicate($e) ? new AwardsException('Please fix the highlighted fields.', 422,
                        ['slug' => 'A category with this slug already exists.']) : $e;
                }

                AuditService::record('anca.category.created', 'anca_category', (string) $id, 'success',
                    ['award_year' => (int) $edition['award_year'], 'slug' => $values['slug'], 'eligibility' => $values['eligibility']],
                    AuditService::actorFrom($user));

                return Result::ok(['category' => self::present($this->categories->find($id))], 'Category created.');
            });
        });
    }

    public function update(int $id, array $input, array $user): array {
        return Result::run(function () use ($id, $input, $user): array {
            AncaAccess::require($user, AncaAccess::SETUP);

            return Database::transaction(function () use ($id, $input, $user): array {
                $probe = $this->categories->find($id);

                if ($probe === null) {
                    throw new AwardsException('Category not found.', 404);
                }

                $edition = $this->editions->find((int) $probe['edition_id'], true); // edition first, then the category
                $category = $this->categories->find($id, true);

                if ($edition === null || $category === null) {
                    throw new AwardsException('Category not found.', 404);
                }

                AncaEditionService::assertWritable($edition);
                [$values, $errors] = $this->validate($input, $category);
                $started = $edition['phase'] !== 'coming_soon';
                $updates = [];

                foreach ($values as $key => $value) {
                    if ((string) $value === (string) ($category[$key] ?? '')) {
                        continue;
                    }

                    if ($started && in_array($key, self::LOCKED_AFTER_START, true)) {
                        $errors[$key] = 'This setting is locked once nominations have opened.';
                        continue;
                    }

                    $updates[$key] = $value;
                }

                if (isset($updates['slug']) && !isset($errors['slug'])
                    && $this->categories->findBySlug((int) $edition['id'], (string) $updates['slug']) !== null
                ) {
                    $errors['slug'] = 'A category with this slug already exists.';
                }

                if ($errors !== []) {
                    throw new AwardsException('Please fix the highlighted fields.', 422, $errors);
                }

                if ($updates === []) {
                    return Result::ok(['category' => self::present($category)], 'No changes to save.');
                }

                try {
                    $this->categories->update($id, $updates);
                } catch (\PDOException $e) {
                    throw self::isDuplicate($e) ? new AwardsException('Please fix the highlighted fields.', 422,
                        ['slug' => 'A category with this slug already exists.']) : $e;
                }

                AuditService::record('anca.category.updated', 'anca_category', (string) $id, 'success', [
                    'award_year' => (int) $edition['award_year'], 'slug' => (string) ($updates['slug'] ?? $category['slug']),
                    'changed' => array_keys($updates),
                ], AuditService::actorFrom($user));

                return Result::ok(['category' => self::present($this->categories->find($id))], 'Category updated.');
            });
        });
    }

    /** Only before nominations open. Later stages' foreign keys make "in use" a hard database refusal too. */
    public function delete(int $id, array $user): array {
        return Result::run(function () use ($id, $user): array {
            AncaAccess::require($user, AncaAccess::SETUP);

            return Database::transaction(function () use ($id, $user): array {
                $probe = $this->categories->find($id);

                if ($probe === null) {
                    throw new AwardsException('Category not found.', 404);
                }

                $edition = $this->editions->find((int) $probe['edition_id'], true);
                $category = $this->categories->find($id, true);

                if ($edition === null || $category === null) {
                    throw new AwardsException('Category not found.', 404);
                }

                AncaEditionService::assertWritable($edition);

                if ($edition['phase'] !== 'coming_soon') {
                    throw new AwardsException('Categories cannot be deleted once nominations have opened.', 409);
                }

                try {
                    $this->categories->delete($id);
                } catch (\PDOException $e) {
                    throw ($e->errorInfo[0] ?? '') === '23000'
                        ? new AwardsException('This category is in use and cannot be deleted.', 409) : $e;
                }

                AuditService::record('anca.category.deleted', 'anca_category', (string) $id, 'success',
                    ['award_year' => (int) $edition['award_year'], 'slug' => (string) $category['slug']],
                    AuditService::actorFrom($user));

                return Result::ok([], 'Category deleted.');
            });
        });
    }

    /** $ids must be exactly the edition's categories in the new order. */
    public function reorder(int $editionId, mixed $ids, array $user): array {
        return Result::run(function () use ($editionId, $ids, $user): array {
            AncaAccess::require($user, AncaAccess::SETUP);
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

                AncaEditionService::assertWritable($edition);
                $existing = array_map('intval', array_column($this->categories->forEdition($editionId), 'id'));
                $given = array_values($order);
                sort($existing);
                sort($given);

                if ($existing !== $given) {
                    throw new AwardsException('The category list is out of date. Refresh and try again.', 409);
                }

                $this->categories->setPositions($editionId, array_values($order));
                AuditService::record('anca.category.reordered', 'anca_edition', (string) $editionId, 'success',
                    ['award_year' => (int) $edition['award_year'], 'count' => count($order)], AuditService::actorFrom($user));

                return Result::ok([], 'Order saved.');
            });
        });
    }

    /** @param array<string, mixed> $row */
    public static function present(array $row): array {
        return [
            'id' => (int) $row['id'],
            'edition_id' => (int) $row['edition_id'],
            'slug' => (string) $row['slug'],
            'name' => (string) $row['name'],
            'description' => (string) $row['description'],
            'prompt' => $row['prompt'],
            'accent' => (string) $row['accent'],
            'eligibility' => (string) $row['eligibility'],
            'eligibility_label' => self::ELIGIBILITY[$row['eligibility']] ?? (string) $row['eligibility'],
            'is_active' => (bool) $row['is_active'],
            'position' => (int) $row['position'],
        ];
    }

    /**
     * Validates the keys present in $input (every field on create).
     *
     * @return array{0: array<string, mixed>, 1: array<string, string>}
     */
    private function validate(array $input, ?array $current): array {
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

        $rawSlug = $input['slug'] ?? null;
        $slug = null;

        if (is_string($rawSlug) && trim($rawSlug) !== '') {
            $slug = strtolower(trim($rawSlug));
        } elseif ($creating) {
            $slug = rtrim(substr(Vocabulary::slugify($values['name'] ?? ''), 0, 60), '-');
        }

        if ($slug !== null) {
            if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) || strlen($slug) < 3 || strlen($slug) > 60) {
                $errors['slug'] = 'Use 3 to 60 lowercase letters, numbers and hyphens.';
            } else {
                $values['slug'] = $slug;
            }
        }

        foreach (['description' => [300, false], 'prompt' => [160, true]] as $key => [$max, $nullable]) {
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
                $values[$key] = $nullable && $text === '' ? null : $text;
            }
        }

        if ($creating || $has('accent')) {
            $accent = $has('accent') ? ($input['accent'] ?? null) : 'gold';

            is_string($accent) && in_array($accent, Vocabulary::ACCENTS, true)
                ? $values['accent'] = $accent : $errors['accent'] = 'Choose an accent.';
        }

        if ($creating || $has('eligibility')) {
            $rule = $has('eligibility') ? ($input['eligibility'] ?? null) : '';

            is_string($rule) && isset(self::ELIGIBILITY[$rule])
                ? $values['eligibility'] = $rule : $errors['eligibility'] = 'Choose who can be nominated.';
        }

        if ($has('is_active')) {
            $flag = Input::bool($input['is_active']);
            $flag === null ? $errors['is_active'] = 'Choose yes or no.' : $values['is_active'] = $flag ? 1 : 0;
        } elseif ($creating) {
            $values['is_active'] = 1;
        }

        return [$values, $errors];
    }

    private static function isDuplicate(\PDOException $e): bool {
        return (int) ($e->errorInfo[1] ?? 0) === 1062;
    }
}