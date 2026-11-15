<?php
declare(strict_types=1);

namespace App\Services\Awards;

use App\Database\Database;
use App\Models\AnaaEdition;
use App\Models\AnaaPhaseWindow;
use App\Services\AuditService;
use App\Models\AnaaCategory;
use App\Models\AnaaPhaseTransition;
use App\Models\AnaaPotentialNominee;

/**
 * Participation periods (and, from Stage 3, the named phase transitions). The admin enters a first
 * and last UTC day; DailyWindow turns them into the stored instants. There is no generic "set
 * phase" here, by design.
 */
final class PhaseService {
    private const WINDOW_PHASES = ['nominations', 'voting'];
    private const MAX_DAYS = 180;

    private static ?self $instance = null;

    public function __construct(private AnaaEdition $editions, private AnaaPhaseWindow $windows,
        private AnaaCategory $categories, private AnaaPotentialNominee $nominees,
        private AnaaPhaseTransition $transitions
    ) {}

    public static function make(): self {
        $db = Database::connection();

        return self::$instance ??= new self(new AnaaEdition($db), new AnaaPhaseWindow($db),
            new AnaaCategory($db), new AnaaPotentialNominee($db), new AnaaPhaseTransition($db));
    }

    /**
     * Rules:
     *  - nominations can be edited while the edition is in coming_soon or nominations; voting also
     *    while it is in voting
     *  - once a period has opened its first day is fixed and it can only be extended
     *  - once it has closed (by date or early close) it is locked for good
     *  - a changed or new first day cannot be in the past (UTC)
     *  - voting must open after nominations close
     */
    public function saveWindow(int $editionId, string $phase, array $input, array $user): array {
        return Result::run(function () use ($editionId, $phase, $input, $user): array {
            Guard::staff($user);

            if (!in_array($phase, self::WINDOW_PHASES, true)) {
                throw new AwardsException('Unknown period.', 404);
            }

            $first = Input::day($input['first_day'] ?? null);
            $last = Input::day($input['last_day'] ?? null);
            $errors = [];

            if ($first === null) {
                $errors['first_day'] = 'Enter a valid first day.';
            }

            if ($last === null) {
                $errors['last_day'] = 'Enter a valid last day.';
            }

            if ($errors === [] && $last < $first) {
                $errors['last_day'] = 'The last day must not be before the first day.';
            }

            if ($errors === []
                && DailyWindow::parseDay($first)->diff(DailyWindow::parseDay($last))->days >= self::MAX_DAYS
            ) {
                $errors['last_day'] = 'A period can last at most ' . self::MAX_DAYS . ' days.';
            }

            if ($errors !== []) {
                throw new AwardsException('Please fix the highlighted fields.', 422, $errors);
            }

            return Database::transaction(function () use ($editionId, $phase, $user, $first, $last): array {
                $edition = $this->editions->find($editionId, true);

                if ($edition === null) {
                    throw new AwardsException('Edition not found.', 404);
                }

                EditionService::assertWritable($edition);
                $editable = $phase === 'nominations'
                    ? ['coming_soon', 'nominations'] : ['coming_soon', 'nominations', 'voting'];

                if (!in_array($edition['phase'], $editable, true)) {
                    throw new AwardsException('This period can no longer be changed.', 409);
                }

                $windows = $this->windows->forEdition($editionId);
                $existing = $windows[$phase] ?? null;
                $now = DailyWindow::now();
                $period = DailyWindow::periodFromDays($first, $last);
                $opens = DailyWindow::parse($period['opens_at']);
                $closes = DailyWindow::parse($period['closes_at']);
                $errors = [];

                if ($closes <= $now) {
                    $errors['last_day'] = 'The period must end in the future.';
                }

                // The voting period only locks (opened or closed) once the edition is in the voting phase.
                // Until then it can still be rescheduled, for example when the nominations review runs long.
                if ($existing !== null && ($phase === 'nominations' || $edition['phase'] === 'voting')) {
                    $existingOpens = DailyWindow::parse((string) $existing['opens_at']);
                    $state = DailyWindow::state($existingOpens, DailyWindow::parse((string) $existing['closes_at']),
                        empty($existing['closed_early_at']) ? null : DailyWindow::parse((string) $existing['closed_early_at']),
                        $now);

                    if ($state['period'] === 'closed') {
                        throw new AwardsException('This period has already closed and can no longer be changed.', 409);
                    }

                    if ($existingOpens <= $now) {
                        if ($first !== (string) $existing['first_day']) {
                            $errors['first_day'] = 'The first day cannot change once the period has opened.';
                        }

                        if ($last < (string) $existing['last_day']) {
                            $errors['last_day'] = 'An open period can only be extended.';
                        }
                    }
                }

                if (($existing === null || $first !== (string) $existing['first_day'])
                    && $first < $now->format(DailyWindow::DAY_FORMAT)
                ) {
                    $errors['first_day'] ??= 'The first day cannot be in the past.';
                }

                $other = $windows[$phase === 'nominations' ? 'voting' : 'nominations'] ?? null;

                if ($other !== null) {
                    if ($phase === 'nominations' && DailyWindow::parse((string) $other['opens_at']) < $closes) {
                        $errors['last_day'] ??= 'Nominations must close before voting opens.';
                    }

                    if ($phase === 'voting' && $opens < DailyWindow::parse((string) $other['closes_at'])) {
                        $errors['first_day'] ??= 'Voting must open after nominations close.';
                    }
                }

                if ($errors !== []) {
                    throw new AwardsException('Please fix the highlighted fields.', 422, $errors);
                }

                $this->windows->save($editionId, $phase, $first, $last, $period['opens_at'], $period['closes_at']);

                AuditService::record('anaa.window.updated', 'anaa_edition', (string) $editionId, 'success', [
                    'award_year' => (int) $edition['award_year'], 'phase' => $phase,
                    'first_day' => $first, 'last_day' => $last,
                    'previous_first_day' => $existing['first_day'] ?? null,
                    'previous_last_day' => $existing['last_day'] ?? null,
                ], AuditService::actorFrom($user));

                return Result::ok(['window' => EditionService::presentWindow(
                    $this->windows->forEdition($editionId)[$phase], $now
                )], 'Period saved.');
            });
        });
    }


    // =========================================================================
    // Transitions
    // =========================================================================
    /** What must be true before a transition, as the admin Phases screen shows it. */
    public function checklist(int $editionId, string $transition): array {
        $edition = $this->editions->find($editionId);

        if ($edition === null) {
            return Result::fail('Edition not found.', 404);
        }

        if ($transition !== 'start_nominations') {
            return Result::fail('Unknown transition.', 404);
        }

        $items = $this->nominationsChecklist($edition);

        return Result::ok([
            'transition' => $transition,
            'items' => $items,
            'ready' => count(array_filter($items, static fn (array $i): bool => !$i['passed'])) === 0,
        ]);
    }

    /** Coming Soon to Nominations. Validated here, on the server, under the edition lock. */
    public function startNominations(int $editionId, array $user): array {
        return Result::run(function () use ($editionId, $user): array {
            Guard::staff($user);

            return Database::transaction(function () use ($editionId, $user): array {
                $edition = $this->editions->find($editionId, true);

                if ($edition === null) {
                    throw new AwardsException('Edition not found.', 404);
                }

                EditionService::assertWritable($edition);

                if ($edition['phase'] !== 'coming_soon') {
                    throw new AwardsException('Nominations have already started for this edition.', 409);
                }

                $items = $this->nominationsChecklist($edition);

                if (array_filter($items, static fn (array $i): bool => !$i['passed']) !== []) {
                    throw new AwardsException('The edition is not ready to open nominations.', 422, [],
                        ['checklist' => $items]);
                }

                $actor = AuditService::actorFrom($user);

                try {
                    $this->transitions->record($editionId, 'coming_soon', 'nominations', (int) $user['id'],
                        $actor['label'], json_encode($items, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
                } catch (\PDOException $e) {
                    throw (int) ($e->errorInfo[1] ?? 0) === 1062
                        ? new AwardsException('Nominations have already started for this edition.', 409) : $e;
                }

                $this->editions->setPhase($editionId, 'nominations');
                AuditService::record('anaa.phase.transitioned', 'anaa_edition', (string) $editionId, 'success', [
                    'award_year' => (int) $edition['award_year'], 'from_phase' => 'coming_soon', 'to_phase' => 'nominations',
                ], $actor);

                return Result::ok(['phase' => 'nominations', 'checklist' => $items], 'The edition is now in Nominations.');
            });
        });
    }

    /** @return list<array{key: string, label: string, passed: bool, detail: ?string}> */
    private function nominationsChecklist(array $edition): array {
        $editionId = (int) $edition['id'];
        $now = DailyWindow::now();
        $items = [];
        $add = static function (string $key, string $label, bool $passed, ?string $detail = null) use (&$items): void {
            $items[] = ['key' => $key, 'label' => $label, 'passed' => $passed, 'detail' => $detail];
        };

        $add('phase', 'The edition is in Coming Soon', $edition['phase'] === 'coming_soon');
        $add('active', 'This is the active edition', $edition['is_active'] !== null && (int) $edition['is_active'] === 1,
            'Members only ever see the active edition.');
        $add('config', 'The award year and eligibility dates are set',
            $edition['eligibility_start'] !== null && $edition['eligibility_end'] !== null);

        $window = $this->windows->forEdition($editionId)['nominations'] ?? null;
        $add('window', 'The nominations period is set and ends in the future',
            $window !== null && DailyWindow::parse((string) $window['closes_at']) > $now,
            $window === null ? 'No nominations period has been saved.' : null);

        $categories = array_values(array_filter($this->categories->forEdition($editionId),
            static fn (array $c): bool => (int) $c['is_active'] === 1));
        $add('categories', 'There is at least one active category', $categories !== []);
        $add('shortlist', 'The shortlist is published', $edition['shortlist_published_at'] !== null);

        $counts = $this->nominees->countByCategory($editionId);

        foreach ($categories as $category) {
            $min = (int) ($category['official_limit'] ?? $edition['default_official_limit']);
            $max = (int) ($category['shortlist_limit'] ?? $edition['default_shortlist_size']);
            $count = $counts[(int) $category['id']] ?? 0;
            $add('category_' . $category['slug'], "{$category['name']}: {$count} candidates (needs {$min} to {$max})",
                $count >= $min && $count <= $max);
        }

        return $items;
    }
}