<?php
declare(strict_types=1);

namespace App\Services\Anca;

use App\Database\Database;
use App\Models\AncaCategory;
use App\Models\AncaEdition;
use App\Services\AuditService;
use App\Services\Awards\AwardsException;
use App\Services\Awards\DailyWindow;
use App\Services\Awards\Input;
use App\Services\Awards\Result;
use DateTimeImmutable;

/**
 * ANCA editions: create, configure, periods, and the Coming Soon to Nominations transition. Every mutation locks the
 * edition row first, so it is serialised with transitions and member submissions. Winners and archived editions are
 * read-only. Reuses the ANAA building blocks that have no ANAA dependency (Result, Input, AwardsException, DailyWindow).
 */
final class AncaEditionService {
    private const PERIOD_KINDS = ['nominations', 'voting'];
    private const MAX_DAYS = 180;
    private const ISO = 'Y-m-d\TH:i:s\Z';

    private static ?self $instance = null;

    public function __construct(private AncaEdition $editions, private AncaCategory $categories) {}

    public static function make(): self {
        $db = Database::connection();

        return self::$instance ??= new self(new AncaEdition($db), new AncaCategory($db));
    }

    // =========================================================================
    // Reading
    // =========================================================================
    /** @return list<array<string, mixed>> newest year first */
    public function list(): array {
        $now = DailyWindow::now();

        return array_map(fn (array $row): array => $this->present($row, $this->editions->periods((int) $row['id']), $now),
            $this->editions->all());
    }

    public function get(int $id): ?array {
        $row = $this->editions->find($id);

        return $row === null ? null : $this->present($row, $this->editions->periods($id), DailyWindow::now());
    }

    public function active(): ?array {
        $row = $this->editions->active();

        return $row === null ? null : $this->present($row, $this->editions->periods((int) $row['id']), DailyWindow::now());
    }

    // =========================================================================
    // Writing
    // =========================================================================
    public function create(array $input, array $user): array {
        return Result::run(function () use ($input, $user): array {
            AncaAccess::require($user, AncaAccess::SETUP);
            [$values, $errors] = $this->validate($input, null);

            if (!isset($values['award_year']) && !isset($errors['award_year'])) {
                $errors['award_year'] = 'Award year is required.';
            }

            if ($errors !== []) {
                throw new AwardsException('Please fix the highlighted fields.', 422, $errors);
            }

            return Database::transaction(function () use ($values, $user): array {
                $year = (int) $values['award_year'];

                if ($this->editions->findByYear($year) !== null) {
                    throw new AwardsException('Please fix the highlighted fields.', 422,
                        ['award_year' => "An edition for {$year} already exists."]);
                }

                // Stage 7 turns this refusal into "archive the previous edition, generate and verify its Honoured Ones
                // snapshot, then create". Until then a new edition can only follow an archived one.
                if ($this->editions->hasUnarchived()) {
                    throw new AwardsException('The current edition must be archived before a new one can be created.', 409);
                }

                try {
                    $id = $this->editions->create([
                        'award_year' => $year,
                        'description' => $values['description'] ?? null,
                        'winners_announce_on' => $values['winners_announce_on'] ?? null,
                        'created_by' => (int) $user['id'],
                    ]);
                } catch (\PDOException $e) {
                    throw self::isDuplicate($e) ? new AwardsException('Another edition is already in progress.', 409) : $e;
                }

                AuditService::record('anca.edition.created', 'anca_edition', (string) $id, 'success',
                    ['award_year' => $year], AuditService::actorFrom($user));

                return Result::ok(['edition' => $this->presentById($id)], 'Edition created.');
            });
        });
    }

    public function update(int $id, array $input, array $user): array {
        return Result::run(function () use ($id, $input, $user): array {
            AncaAccess::require($user, AncaAccess::SETUP);

            return Database::transaction(function () use ($id, $input, $user): array {
                $edition = $this->editions->find($id, true);

                if ($edition === null) {
                    throw new AwardsException('Edition not found.', 404);
                }

                self::assertWritable($edition);
                [$values, $errors] = $this->validate($input, $edition);

                if ($edition['phase'] !== 'coming_soon' && isset($values['award_year'])
                    && (int) $values['award_year'] !== (int) $edition['award_year']
                ) {
                    $errors['award_year'] = 'The award year is locked once nominations have opened.';
                }

                if (isset($values['award_year']) && !isset($errors['award_year'])
                    && (int) $values['award_year'] !== (int) $edition['award_year']
                    && $this->editions->findByYear((int) $values['award_year']) !== null
                ) {
                    $errors['award_year'] = "An edition for {$values['award_year']} already exists.";
                }

                if ($errors !== []) {
                    throw new AwardsException('Please fix the highlighted fields.', 422, $errors);
                }

                $updates = [];

                foreach ($values as $field => $value) {
                    if ((string) ($value ?? '') !== (string) ($edition[$field] ?? '')) {
                        $updates[$field] = $value;
                    }
                }

                if ($updates === []) {
                    return Result::ok(['edition' => $this->presentById($id)], 'No changes to save.');
                }

                try {
                    $this->editions->update($id, $updates);
                } catch (\PDOException $e) {
                    throw self::isDuplicate($e) ? new AwardsException('Please fix the highlighted fields.', 422,
                        ['award_year' => 'An edition for that year already exists.']) : $e;
                }

                AuditService::record('anca.edition.updated', 'anca_edition', (string) $id, 'success',
                    ['award_year' => (int) ($updates['award_year'] ?? $edition['award_year']), 'changed' => array_keys($updates)],
                    AuditService::actorFrom($user));

                return Result::ok(['edition' => $this->presentById($id)], 'Edition updated.');
            });
        });
    }

    /**
     * Rules: nominations are editable in Coming Soon and Nominations, voting also in the review phase and in Voting.
     * Once a period has opened its first day is fixed and it can only be extended; once closed it is locked. A new or
     * changed first day cannot be in the past (UTC), and voting must open after nominations close.
     */
    public function savePeriod(int $editionId, string $kind, array $input, array $user): array {
        return Result::run(function () use ($editionId, $kind, $input, $user): array {
            AncaAccess::require($user, AncaAccess::SETUP);

            if (!in_array($kind, self::PERIOD_KINDS, true)) {
                throw new AwardsException('Unknown period.', 404);
            }

            $first = Input::day($input['first_day'] ?? null);
            $last = Input::day($input['last_day'] ?? null);
            $errors = [];

            $first === null && $errors['first_day'] = 'Enter a valid first day.';
            $last === null && $errors['last_day'] = 'Enter a valid last day.';

            if ($errors === [] && $last < $first) {
                $errors['last_day'] = 'The last day must not be before the first day.';
            }

            if ($errors === [] && DailyWindow::parseDay($first)->diff(DailyWindow::parseDay($last))->days >= self::MAX_DAYS) {
                $errors['last_day'] = 'A period can last at most ' . self::MAX_DAYS . ' days.';
            }

            if ($errors !== []) {
                throw new AwardsException('Please fix the highlighted fields.', 422, $errors);
            }

            return Database::transaction(function () use ($editionId, $kind, $user, $first, $last): array {
                $edition = $this->editions->find($editionId, true);

                if ($edition === null) {
                    throw new AwardsException('Edition not found.', 404);
                }

                self::assertWritable($edition);
                $editable = $kind === 'nominations'
                    ? ['coming_soon', 'nominations'] : ['coming_soon', 'nominations', 'nomination_review', 'voting'];

                if (!in_array($edition['phase'], $editable, true)) {
                    throw new AwardsException('This period can no longer be changed.', 409);
                }

                $periods = $this->editions->periods($editionId);
                $existing = $periods[$kind] ?? null;
                $now = DailyWindow::now();
                $window = DailyWindow::periodFromDays($first, $last);
                $opens = DailyWindow::parse($window['opens_at']);
                $closes = DailyWindow::parse($window['closes_at']);
                $errors = [];

                if ($closes <= $now) {
                    $errors['last_day'] = 'The period must end in the future.';
                }

                // The voting period only locks once the edition is in the voting phase.
                if ($existing !== null && ($kind === 'nominations' || $edition['phase'] === 'voting')) {
                    if (AncaWindow::state($existing, $now)['period'] === 'closed') {
                        throw new AwardsException('This period has already closed and can no longer be changed.', 409);
                    }

                    if (DailyWindow::parse((string) $existing['opens_at']) <= $now) {
                        $first !== (string) $existing['first_day']
                            && $errors['first_day'] = 'The first day cannot change once the period has opened.';
                        $last < (string) $existing['last_day']
                            && $errors['last_day'] = 'An open period can only be extended.';
                    }
                }

                if (($existing === null || $first !== (string) $existing['first_day'])
                    && $first < $now->format(DailyWindow::DAY_FORMAT)
                ) {
                    $errors['first_day'] ??= 'The first day cannot be in the past.';
                }

                $other = $periods[$kind === 'nominations' ? 'voting' : 'nominations'] ?? null;

                if ($other !== null) {
                    if ($kind === 'nominations' && DailyWindow::parse((string) $other['opens_at']) < $closes) {
                        $errors['last_day'] ??= 'Nominations must close before voting opens.';
                    }

                    if ($kind === 'voting' && $opens < DailyWindow::parse((string) $other['closes_at'])) {
                        $errors['first_day'] ??= 'Voting must open after nominations close.';
                    }
                }

                if ($errors !== []) {
                    throw new AwardsException('Please fix the highlighted fields.', 422, $errors);
                }

                $this->editions->savePeriod($editionId, $kind, $first, $last, $window['opens_at'], $window['closes_at']);

                AuditService::record('anca.period.updated', 'anca_edition', (string) $editionId, 'success', [
                    'award_year' => (int) $edition['award_year'], 'kind' => $kind, 'first_day' => $first, 'last_day' => $last,
                    'previous_first_day' => $existing['first_day'] ?? null, 'previous_last_day' => $existing['last_day'] ?? null,
                ], AuditService::actorFrom($user));

                return Result::ok(['period' => self::presentPeriod($this->editions->periods($editionId)[$kind], $now)],
                    'Period saved.');
            });
        });
    }

    // =========================================================================
    // Coming Soon to Nominations
    // =========================================================================
    public function checklist(int $editionId): array {
        $edition = $this->editions->find($editionId);

        if ($edition === null) {
            return Result::fail('Edition not found.', 404);
        }

        $items = $this->nominationsChecklist($edition, DailyWindow::now());

        return Result::ok([
            'transition' => 'start_nominations',
            'items' => $items,
            'ready' => array_filter($items, static fn (array $i): bool => !$i['passed']) === [],
        ]);
    }

    /** Validated on the server, under the edition lock. Nothing opens by date: this is the controlled transition. */
    public function startNominations(int $editionId, array $user): array {
        return Result::run(function () use ($editionId, $user): array {
            AncaAccess::require($user, AncaAccess::SETUP);

            return Database::transaction(function () use ($editionId, $user): array {
                $edition = $this->editions->find($editionId, true);

                if ($edition === null) {
                    throw new AwardsException('Edition not found.', 404);
                }

                self::assertWritable($edition);

                if ($edition['phase'] !== 'coming_soon') {
                    throw new AwardsException('Nominations have already started for this edition.', 409);
                }

                $items = $this->nominationsChecklist($edition, DailyWindow::now());

                if (array_filter($items, static fn (array $i): bool => !$i['passed']) !== []) {
                    throw new AwardsException('The edition is not ready to open nominations.', 422, [], ['checklist' => $items]);
                }

                if (!$this->editions->advance($editionId, 'coming_soon', 'nominations')) {
                    throw new AwardsException('Nominations have already started for this edition.', 409);
                }

                AuditService::record('anca.phase.transitioned', 'anca_edition', (string) $editionId, 'success',
                    ['award_year' => (int) $edition['award_year'], 'from_phase' => 'coming_soon', 'to_phase' => 'nominations'],
                    AuditService::actorFrom($user));

                return Result::ok(['phase' => 'nominations', 'checklist' => $items], 'The edition is now in Nominations.');
            });
        });
    }

    // =========================================================================
    // Presentation
    // =========================================================================
    /**
     * @param array<string, mixed> $edition
     * @param array<string, array<string, mixed>> $periods keyed by kind
     */
    public function present(array $edition, array $periods, DateTimeImmutable $now): array {
        $phase = (string) $edition['phase'];

        return [
            'id' => (int) $edition['id'],
            'award_year' => (int) $edition['award_year'],
            'is_active' => $edition['is_active'] !== null && (int) $edition['is_active'] === 1,
            'phase' => $phase,
            'phase_label' => AncaPhase::LABELS[$phase] ?? $phase,
            'read_only' => AncaPhase::isReadOnly($phase),
            'description' => $edition['description'],
            'winners_announce_on' => $edition['winners_announce_on'],
            'winners_published_at' => self::iso($edition['winners_published_at']),
            'archived_at' => self::iso($edition['archived_at']),
            'periods' => [
                'nominations' => isset($periods['nominations']) ? self::presentPeriod($periods['nominations'], $now) : null,
                'voting' => isset($periods['voting']) ? self::presentPeriod($periods['voting'], $now) : null,
            ],
        ];
    }

    /** @param array<string, mixed> $period */
    public static function presentPeriod(array $period, DateTimeImmutable $now): array {
        return [
            'kind' => (string) $period['kind'],
            'first_day' => (string) $period['first_day'],
            'last_day' => (string) $period['last_day'],
            'opens_at' => self::iso((string) $period['opens_at']),
            'closes_at' => self::iso((string) $period['closes_at']),
            'closed_early_at' => self::iso($period['closed_early_at'] ?? null),
            'review_confirmed_at' => self::iso($period['review_confirmed_at'] ?? null),
            'state' => AncaWindow::state($period, $now),
        ];
    }

    /** Winners and archived editions never change through ordinary management. */
    public static function assertWritable(array $edition): void {
        if (AncaPhase::isReadOnly((string) $edition['phase'])) {
            throw new AwardsException('This edition is read-only.', 409);
        }
    }

    // =========================================================================
    // Internals
    // =========================================================================
    private function presentById(int $id): array {
        $row = $this->editions->find($id);

        if ($row === null) {
            throw new AwardsException('Edition not found.', 404);
        }

        return $this->present($row, $this->editions->periods($id), DailyWindow::now());
    }

    /** @return list<array{key: string, label: string, passed: bool, detail: ?string}> */
    private function nominationsChecklist(array $edition, DateTimeImmutable $now): array {
        $editionId = (int) $edition['id'];
        $period = $this->editions->periods($editionId)['nominations'] ?? null;
        $items = [];
        $add = static function (string $key, string $label, bool $passed, ?string $detail = null) use (&$items): void {
            $items[] = ['key' => $key, 'label' => $label, 'passed' => $passed, 'detail' => $detail];
        };

        $add('phase', 'The edition is in Coming Soon', $edition['phase'] === 'coming_soon');
        $add('active', 'This is the active edition', $edition['is_active'] !== null && (int) $edition['is_active'] === 1);
        $add('period', 'The nominations period is set and ends in the future',
            $period !== null && DailyWindow::parse((string) $period['closes_at']) > $now,
            $period === null ? 'No nominations period has been saved.' : null);
        $add('categories', 'There is at least one active category',
            array_filter($this->categories->forEdition($editionId), static fn (array $c): bool => (int) $c['is_active'] === 1) !== []);

        return $items;
    }

    /**
     * Validates only the keys present in $input.
     *
     * @return array{0: array<string, mixed>, 1: array<string, string>}
     */
    private function validate(array $input, ?array $current): array {
        $values = [];
        $errors = [];
        $has = static fn (string $key): bool => array_key_exists($key, $input);

        if ($has('award_year')) {
            $year = Input::intIn($input['award_year'], 2000, 2100);
            $year === null ? $errors['award_year'] = 'Enter a year between 2000 and 2100.' : $values['award_year'] = $year;
        }

        if ($has('description')) {
            $raw = $input['description'];

            if ($raw !== null && !is_string($raw)) {
                $errors['description'] = 'Description must be text.';
            } else {
                $text = $raw === null ? '' : Input::clean($raw, true);

                if (mb_strlen($text) > 2000) {
                    $errors['description'] = 'Description must be 2000 characters or fewer.';
                } else {
                    $values['description'] = $text === '' ? null : $text;
                }
            }
        }

        if ($has('winners_announce_on')) {
            $raw = $input['winners_announce_on'];

            if ($raw === null || $raw === '') {
                $values['winners_announce_on'] = null;
            } elseif (($day = Input::day($raw)) === null) {
                $errors['winners_announce_on'] = 'Enter a valid date.';
            } elseif ($day !== (string) ($current['winners_announce_on'] ?? '') && $day < gmdate('Y-m-d')) {
                $errors['winners_announce_on'] = 'The announcement date cannot be in the past.';
            } else {
                $values['winners_announce_on'] = $day;
            }
        }

        return [$values, $errors];
    }

    private static function isDuplicate(\PDOException $e): bool {
        return (int) ($e->errorInfo[1] ?? 0) === 1062;
    }

    private static function iso(?string $dateTime): ?string {
        return $dateTime === null || $dateTime === '' ? null : DailyWindow::parse($dateTime)->format(self::ISO);
    }
}