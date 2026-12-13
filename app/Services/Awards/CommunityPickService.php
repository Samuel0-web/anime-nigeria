<?php
declare(strict_types=1);

namespace App\Services\Awards;

use App\Database\Database;
use App\Models\AnaaCommunityPick;
use App\Models\AnaaEdition;
use App\Models\AnaaEntry;
use App\Services\AnnouncementService;
use App\Services\AuditService;

/**
 * Community Picks: admin-curated catalogue entries highlighted on the member Overview. They are never derived
 * from nominations, votes or popularity. Every mutation locks the edition row first, so the 12-pick limit and
 * the order cannot be raced. A pick is editable in every phase until the edition is archived, including after
 * winners are published, and it survives its catalogue entry being archived later.
 */
final class CommunityPickService {
    public const MAX_PICKS = 12;
    public const LABEL_MAX = 40;
    private const LIST_LIMIT = 100;

    private static ?self $instance = null;

    public function __construct(private AnaaEdition $editions, private AnaaCommunityPick $picks,
        private AnaaEntry $entries, private CatalogueService $catalogue
    ) {}

    public static function make(): self {
        $db = Database::connection();

        return self::$instance ??= new self(new AnaaEdition($db), new AnaaCommunityPick($db), new AnaaEntry($db),
            CatalogueService::make());
    }

    // =========================================================================
    // Reading
    // =========================================================================
    public function list(int $editionId): array {
        $edition = $this->editions->find($editionId);

        if ($edition === null) {
            return Result::fail('Edition not found.', 404);
        }

        return Result::ok([
            'items' => array_map([$this, 'present'], $this->picks->forEdition($editionId)),
            'max' => self::MAX_PICKS,
            'label_max' => self::LABEL_MAX,
            'editable' => !self::isArchived($edition),
        ]);
    }

    /** Catalogue entries that can still be picked: not archived, any type, not already a pick of this edition. */
    public function available(int $editionId, array $query): array {
        if ($this->editions->find($editionId) === null) {
            return Result::fail('Edition not found.', 404);
        }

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
            if (in_array($type, Vocabulary::ENTRY_TYPES, true)) {
                $filters['entry_type'] = $type;
            } else {
                $errors['entry_type'] = 'Unknown entry type.';
            }
        }

        if ($errors !== []) {
            return Result::fail('Please fix the filters.', 422, $errors);
        }

        $offset = max(0, (int) ($query['offset'] ?? 0));
        $limit = min(self::LIST_LIMIT, max(1, (int) ($query['limit'] ?? 25)));
        $rows = $this->picks->searchAvailable($editionId, $filters, $offset, $limit);
        $total = $this->picks->countAvailable($editionId, $filters);

        return Result::ok([
            'items' => array_map([$this->catalogue, 'present'], $rows),
            'total' => $total,
            'has_more' => $offset + count($rows) < $total,
        ]);
    }

    /**
     * The edition's picks for the member Overview, in the admin's order. Only what the member pages draw: no
     * ids, no admin fields. An entry archived after it was picked stays.
     *
     * @return list<array{title: string, entry_type: string, parent_title: ?string, attributes: array<string, mixed>, image_url: ?string, label: ?string, accent: ?string}>
     */
    public function forMember(int $editionId): array {
        $items = [];

        foreach ($this->picks->forEdition($editionId) as $row) {
            $attributes = json_decode((string) ($row['attributes'] ?? ''), true);
            $items[] = [
                'title' => (string) $row['title'],
                'entry_type' => (string) $row['entry_type'],
                'parent_title' => $row['parent_title'] ?? null,
                'attributes' => is_array($attributes) ? $attributes : [],
                'image_url' => AnnouncementService::resolveImageUrl($row['image']),
                'label' => $row['label'],
                'accent' => $row['accent'],
            ];
        }

        return $items;
    }

    // =========================================================================
    // Writing
    // =========================================================================
    public function add(int $editionId, array $input, array $user): array {
        return Result::run(function () use ($editionId, $input, $user): array {
            Guard::staff($user);

            return Database::transaction(function () use ($editionId, $input, $user): array {
                $edition = $this->editions->find($editionId, true);

                if ($edition === null) {
                    throw new AwardsException('Edition not found.', 404);
                }

                self::assertEditable($edition);
                [$values, $errors] = $this->validate($input, true);

                if ($errors !== []) {
                    throw new AwardsException('Please fix the highlighted fields.', 422, $errors);
                }

                if ($this->picks->countForEdition($editionId) >= self::MAX_PICKS) {
                    throw new AwardsException('An edition can have at most ' . self::MAX_PICKS . ' Community Picks. Remove one first.', 409);
                }

                $entry = $this->entries->find((int) $values['entry_id'], true);

                if ($entry === null) {
                    throw new AwardsException('Please fix the highlighted fields.', 422,
                        ['entry_id' => 'Choose an existing catalogue entry.']);
                }

                if ($entry['archived_at'] !== null) {
                    throw new AwardsException('Please fix the highlighted fields.', 422,
                        ['entry_id' => 'Archived entries cannot be picked.']);
                }

                $already = new AwardsException('Please fix the highlighted fields.', 422,
                    ['entry_id' => 'This entry is already a Community Pick.']);

                if ($this->picks->findByEntry($editionId, (int) $entry['id']) !== null) {
                    throw $already;
                }

                try {
                    $id = $this->picks->insert([
                        'edition_id' => $editionId,
                        'entry_id' => (int) $entry['id'],
                        'label' => $values['label'],
                        'accent' => $values['accent'],
                        'position' => $this->picks->nextPosition($editionId),
                        'added_by' => (int) $user['id'],
                    ]);
                } catch (\PDOException $e) {
                    throw self::isDuplicate($e) ? $already : $e;
                }

                AuditService::record('anaa.pick.added', 'anaa_edition', (string) $editionId, 'success', [
                    'award_year' => (int) $edition['award_year'], 'entry_id' => (int) $entry['id'],
                    'title' => (string) $entry['title'], 'accent' => $values['accent'],
                ], AuditService::actorFrom($user));

                return Result::ok(['pick' => $this->present($this->picks->findView($id))], 'Community Pick added.');
            });
        });
    }

    /** Changes the label and/or the accent. The entry itself cannot change: remove the pick and add another. */
    public function update(int $id, array $input, array $user): array {
        return Result::run(function () use ($id, $input, $user): array {
            Guard::staff($user);

            return Database::transaction(function () use ($id, $input, $user): array {
                $probe = $this->picks->find($id);

                if ($probe === null) {
                    throw new AwardsException('Community Pick not found.', 404);
                }

                $edition = $this->editions->find((int) $probe['edition_id'], true);
                $pick = $this->picks->find($id, true);

                if ($edition === null || $pick === null) {
                    throw new AwardsException('Community Pick not found.', 404);
                }

                self::assertEditable($edition);
                [$values, $errors] = $this->validate($input, false);

                if ($errors !== []) {
                    throw new AwardsException('Please fix the highlighted fields.', 422, $errors);
                }

                $updates = [];
                $changed = [];

                foreach (['label', 'accent'] as $key) {
                    if (array_key_exists($key, $values) && (string) ($values[$key] ?? '') !== (string) ($pick[$key] ?? '')) {
                        $updates[$key] = $values[$key];
                        $changed[] = $key;
                    }
                }

                if ($changed === []) {
                    return Result::ok(['pick' => $this->present($this->picks->findView($id))], 'No changes to save.');
                }

                $this->picks->update($id, $updates);
                $view = $this->picks->findView($id);

                AuditService::record('anaa.pick.updated', 'anaa_edition', (string) $edition['id'], 'success', [
                    'award_year' => (int) $edition['award_year'], 'entry_id' => (int) $pick['entry_id'],
                    'title' => (string) $view['title'], 'changed' => $changed,
                ], AuditService::actorFrom($user));

                return Result::ok(['pick' => $this->present($view)], 'Community Pick updated.');
            });
        });
    }

    public function remove(int $id, array $user): array {
        return Result::run(function () use ($id, $user): array {
            Guard::staff($user);

            return Database::transaction(function () use ($id, $user): array {
                $probe = $this->picks->find($id);

                if ($probe === null) {
                    throw new AwardsException('Community Pick not found.', 404);
                }

                $editionId = (int) $probe['edition_id'];
                $edition = $this->editions->find($editionId, true);
                $pick = $this->picks->find($id, true);
                $view = $this->picks->findView($id);

                if ($edition === null || $pick === null || $view === null) {
                    throw new AwardsException('Community Pick not found.', 404);
                }

                self::assertEditable($edition);
                $this->picks->delete($id);
                $this->picks->setPositions($this->picks->idsForEdition($editionId)); // keep the order gap-free

                AuditService::record('anaa.pick.removed', 'anaa_edition', (string) $editionId, 'success', [
                    'award_year' => (int) $edition['award_year'], 'entry_id' => (int) $pick['entry_id'],
                    'title' => (string) $view['title'],
                ], AuditService::actorFrom($user));

                return Result::ok([], 'Community Pick removed.');
            });
        });
    }

    /** $ids must be exactly the edition's picks in the new order. */
    public function reorder(int $editionId, mixed $ids, array $user): array {
        return Result::run(function () use ($editionId, $ids, $user): array {
            Guard::staff($user);
            $order = [];

            foreach (is_array($ids) ? $ids : [] as $value) {
                $number = Input::intIn($value, 1, 999999999);

                if ($number === null || isset($order[$number])) {
                    throw new AwardsException('The Community Picks list is invalid.', 422);
                }

                $order[$number] = $number;
            }

            return Database::transaction(function () use ($editionId, $order, $user): array {
                $edition = $this->editions->find($editionId, true);

                if ($edition === null) {
                    throw new AwardsException('Edition not found.', 404);
                }

                self::assertEditable($edition);
                $existing = $this->picks->idsForEdition($editionId);
                $given = array_values($order);
                sort($existing);
                sort($given);

                if ($existing !== $given) {
                    throw new AwardsException('The Community Picks list is out of date. Refresh and try again.', 409);
                }

                $this->picks->setPositions(array_values($order));
                AuditService::record('anaa.pick.reordered', 'anaa_edition', (string) $editionId, 'success',
                    ['award_year' => (int) $edition['award_year'], 'count' => count($order)],
                    AuditService::actorFrom($user));

                return Result::ok([], 'Order saved.');
            });
        });
    }

    // =========================================================================
    // Presentation
    // =========================================================================
    /** @param array<string, mixed> $row a joined pick row (AnaaCommunityPick::findView / forEdition) */
    public function present(array $row): array {
        return [
            'id' => (int) $row['id'],
            'entry_id' => (int) $row['entry_id'],
            'title' => (string) $row['title'],
            'entry_type' => (string) $row['entry_type'],
            'parent_title' => $row['parent_title'] ?? null,
            'image_url' => AnnouncementService::resolveImageUrl($row['image']),
            'archived' => $row['archived_at'] !== null,
            'label' => $row['label'],
            'accent' => $row['accent'] === null ? null : (string) $row['accent'],
            'position' => (int) $row['position'],
        ];
    }

    // =========================================================================
    // Internals
    // =========================================================================
    /** Only an archived edition is read-only for picks (winners-phase editions stay editable). */
    private static function assertEditable(array $edition): void {
        if (self::isArchived($edition)) {
            throw new AwardsException('This edition is archived. Community Picks can no longer be changed.', 409);
        }
    }

    private static function isArchived(array $edition): bool {
        return $edition['archived_at'] !== null || $edition['phase'] === 'archived';
    }

    /**
     * entry_id (create only), accent (optional) and label (optional, up to 40 characters).
     *
     * @return array{0: array<string, mixed>, 1: array<string, string>}
     */
    private function validate(array $input, bool $creating): array {
        $values = [];
        $errors = [];

        if ($creating) {
            $entryId = Input::intIn($input['entry_id'] ?? null, 1, 999999999);

            if ($entryId === null) {
                $errors['entry_id'] = 'Choose a catalogue entry.';
            } else {
                $values['entry_id'] = $entryId;
            }
        }

        if (array_key_exists('accent', $input)) {
            $accent = $input['accent'];

            if ($accent === null || $accent === '') {
                $values['accent'] = null;
            } elseif (is_string($accent) && in_array($accent, Vocabulary::ACCENTS, true)) {
                $values['accent'] = $accent;
            } else {
                $errors['accent'] = 'Choose one of the listed colours.';
            }
        } elseif ($creating) {
            $values['accent'] = null;
        }

        if (array_key_exists('label', $input)) {
            $raw = $input['label'];

            if ($raw === null || $raw === '') {
                $values['label'] = null;
            } elseif (!is_string($raw)) {
                $errors['label'] = 'Label must be text.';
            } else {
                $text = Input::clean($raw);

                if (mb_strlen($text) > self::LABEL_MAX) {
                    $errors['label'] = 'Label must be ' . self::LABEL_MAX . ' characters or fewer.';
                } else {
                    $values['label'] = $text === '' ? null : $text;
                }
            }
        } elseif ($creating) {
            $values['label'] = null;
        }

        return [$values, $errors];
    }

    private static function isDuplicate(\PDOException $e): bool {
        return (int) ($e->errorInfo[1] ?? 0) === 1062;
    }
}