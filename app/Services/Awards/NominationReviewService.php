<?php
declare(strict_types=1);

namespace App\Services\Awards;

use App\Database\Database;
use App\Models\AnaaCategory;
use App\Models\AnaaEdition;
use App\Models\AnaaNomination;
use App\Models\AnaaNominationSnapshot;
use App\Models\AnaaOfficialNominee;
use App\Models\AnaaPhaseTransition;
use App\Models\AnaaPhaseWindow;
use App\Models\AnaaPotentialNominee;
use App\Services\AnnouncementService;
use App\Services\AuditService;
use DateTimeImmutable;

/**
 * Closing nominations, the frozen ranking, confirming the official nominees and opening voting.
 * Counts are only ever read here, never written, and the ranking comes from Ranking, so an
 * administrator cannot change a candidate's count or position. Confirmation is a protected
 * (step-up) action: the API calls prepareConfirm() and commitConfirm() through
 * ProtectedChangeService::execute(), which opens the transaction and writes the audit row.
 *
 * $now is injectable only so the clock can be tested; callers outside tests omit it.
 */
final class NominationReviewService {
    public const MIN_NOMINEES = 2;
    private const ISO = 'Y-m-d\TH:i:s\Z';

    private static ?self $instance = null;

    public function __construct(private AnaaEdition $editions, private AnaaPhaseWindow $windows,
        private AnaaCategory $categories, private AnaaPotentialNominee $potential, private AnaaNomination $nominations,
        private AnaaNominationSnapshot $snapshots, private AnaaOfficialNominee $official,
        private AnaaPhaseTransition $transitions
    ) {}

    public static function make(): self {
        $db = Database::connection();

        return self::$instance ??= new self(new AnaaEdition($db), new AnaaPhaseWindow($db), new AnaaCategory($db),
            new AnaaPotentialNominee($db), new AnaaNomination($db), new AnaaNominationSnapshot($db),
            new AnaaOfficialNominee($db), new AnaaPhaseTransition($db));
    }

    // =========================================================================
    // Reading
    // =========================================================================
    /** The review screen: live counts until the ranking is generated, then the frozen ranking. */
    public function review(int $editionId, ?DateTimeImmutable $now = null): array {
        $now ??= DailyWindow::now();
        $edition = $this->editions->find($editionId);

        if ($edition === null) {
            return Result::fail('Edition not found.', 404);
        }

        $window = $this->windows->forEdition($editionId)['nominations'] ?? null;
        $state = $window === null ? null : $this->windowState($window, $now);
        $closed = $state !== null && $state['period'] === 'closed';
        $generated = $this->snapshots->existsFor($editionId);
        $confirmed = $window !== null && $window['review_confirmed_at'] !== null;
        $official = [];

        foreach ($this->official->forEdition($editionId) as $row) {
            $official[(int) $row['category_id']][(int) $row['entry_id']] = $row;
        }

        $entries = [];
        $generatedAt = null;

        if ($generated) {
            foreach ($this->snapshots->forEdition($editionId) as $row) {
                $generatedAt ??= (string) $row['generated_at'];
                $entries[(int) $row['category_id']][] = [
                    'id' => (int) $row['potential_nominee_id'], 'entry_id' => (int) $row['entry_id'],
                    'title' => (string) $row['title'], 'parent_title' => $row['parent_title'], 'image' => $row['image'],
                    'count' => (int) $row['nomination_count'], 'members' => (int) $row['distinct_members'],
                    'rank' => (int) $row['rank_position'], 'qualifies' => (bool) $row['qualifies'],
                    'cutoff' => (bool) $row['is_cutoff_tie'],
                ];
            }
        } else {
            $live = $this->nominations->liveCounts($editionId);

            foreach ($this->categories->forEdition($editionId) as $category) {
                if ((int) $category['is_active'] !== 1) {
                    continue;
                }

                $rows = $this->potential->forCategory((int) $category['id']);
                $totals = [];

                foreach ($rows as $row) {
                    $totals[(int) $row['id']] = $live[(int) $row['id']]['total'] ?? 0;
                }

                $ranked = Ranking::rank($totals, $this->limitFor($category, $edition));

                foreach ($rows as $row) {
                    $id = (int) $row['id'];
                    $entries[(int) $category['id']][] = [
                        'id' => $id, 'entry_id' => (int) $row['entry_id'], 'title' => (string) $row['title'],
                        'parent_title' => $row['parent_title'], 'image' => $row['image'],
                        'count' => $totals[$id], 'members' => $live[$id]['members'] ?? 0,
                        'rank' => $ranked[$id]['rank'], 'qualifies' => $ranked[$id]['qualifies'],
                        'cutoff' => $ranked[$id]['cutoff_tie'],
                    ];
                }
            }
        }

        $categories = [];

        foreach ($this->categories->forEdition($editionId) as $category) {
            if ((int) $category['is_active'] !== 1) {
                continue;
            }

            $cid = (int) $category['id'];
            $list = $entries[$cid] ?? [];
            usort($list, static fn (array $a, array $b): int
                => [$a['rank'], strtolower($a['title'])] <=> [$b['rank'], strtolower($b['title'])]);
            $total = array_sum(array_column($list, 'count'));
            $qualified = count(array_filter($list, static fn (array $e): bool => $e['qualifies']));

            $categories[] = [
                'category' => ['id' => $cid, 'slug' => (string) $category['slug'], 'name' => (string) $category['name']],
                'limit' => $this->limitFor($category, $edition),
                'minimum' => self::MIN_NOMINEES,
                'total_submissions' => $total,
                'qualified' => $qualified,
                'needs_exception' => !$confirmed && $qualified < self::MIN_NOMINEES,
                'cutoff_tie' => count(array_filter($list, static fn (array $e): bool => $e['cutoff'])) > 0,
                'candidates' => array_map(static fn (array $e): array => [
                    'id' => $e['id'],
                    'entry_id' => $e['entry_id'],
                    'title' => $e['title'],
                    'parent_title' => $e['parent_title'],
                    'image_url' => AnnouncementService::resolveImageUrl($e['image']),
                    'nominations' => $e['count'],
                    'distinct_members' => $e['members'],
                    'share' => $total > 0 ? round($e['count'] / $total * 100, 1) : null,
                    'repeat_ratio' => $e['members'] > 0 ? round($e['count'] / $e['members'], 1) : null,
                    'rank' => $e['rank'],
                    'qualifies' => $e['qualifies'],
                    'cutoff_tie' => $e['cutoff'],
                    'official' => isset($official[$cid][$e['entry_id']]),
                ], $list),
            ];
        }

        $inNominations = $edition['phase'] === 'nominations';

        return Result::ok([
            'phase' => (string) $edition['phase'],
            'state' => $generated ? 'final' : 'live',
            'window' => $state === null ? null : $state + [
                'opens_at' => self::iso((string) $window['opens_at']),
                'closes_at' => self::iso((string) $window['closes_at']),
                'closed_early_at' => self::iso($window['closed_early_at'] ?? null),
            ],
            'generated_at' => self::iso($generatedAt),
            'confirmed' => $confirmed,
            'confirmed_at' => $confirmed ? self::iso((string) $window['review_confirmed_at']) : null,
            'can_generate' => $inNominations && $closed && !$generated,
            'can_confirm' => $inNominations && $closed && $generated && !$confirmed,
            'categories' => $categories,
        ]);
    }

    public function votingChecklist(int $editionId, ?DateTimeImmutable $now = null): array {
        $edition = $this->editions->find($editionId);

        if ($edition === null) {
            return Result::fail('Edition not found.', 404);
        }

        $items = $this->buildVotingChecklist($edition, $now ?? DailyWindow::now());

        return Result::ok([
            'transition' => 'start_voting',
            'items' => $items,
            'ready' => array_filter($items, static fn (array $i): bool => !$i['passed']) === [],
        ]);
    }

    // =========================================================================
    // Closing and ranking
    // =========================================================================
    /**
     * Validation only, no writes. Closing early ends the nominations period now and needs a reason of
     * 10 to 500 characters. It never starts voting: rankings, confirmation and startVoting are separate
     * steps. Returns what ProtectedChangeService expects.
     */
    public function prepareCloseEarly(int $editionId, array $user, array $input, ?DateTimeImmutable $now = null): array {
        $now ??= DailyWindow::now();
        $fail = static fn (array $errors, string $reason): array => ['errors' => $errors, 'reason' => $reason];

        try {
            Guard::staff($user);
        } catch (AwardsException $e) {
            return $fail(['permission' => $e->getMessage()], 'forbidden');
        }

        $reason = is_string($input['reason'] ?? null) ? Input::clean($input['reason']) : '';

        if (mb_strlen($reason) < 10 || mb_strlen($reason) > 500) {
            return $fail(['reason' => 'Give a reason of 10 to 500 characters.'], 'validation');
        }

        $edition = $this->editions->find($editionId);

        if ($edition === null) {
            return $fail(['edition' => 'Edition not found.'], 'not_found');
        }

        $problem = $this->closeEarlyProblem($edition, $now);

        return $problem !== null
            ? $fail(['edition' => $problem], 'precondition')
            : ['context' => ['edition_id' => $editionId, 'reason' => $reason]];
    }

    /**
     * Runs inside the transaction ProtectedChangeService opens. Re-checks under the edition lock and
     * returns the summary and audit metadata that service records, so it does not audit by itself.
     *
     * @param array<string, mixed> $context from prepareCloseEarly()
     * @return array{summary: list<string>, metadata: array<string, mixed>}
     */
    public function commitCloseEarly(array $context, array $user, ?DateTimeImmutable $now = null): array {
        $now ??= DailyWindow::now();

        return Database::transaction(function () use ($context, $user, $now): array {
            $editionId = (int) $context['edition_id'];
            $edition = $this->editions->find($editionId, true);

            if ($edition === null) {
                throw new AwardsException('Edition not found.', 404);
            }

            $problem = $this->closeEarlyProblem($edition, $now);

            if ($problem !== null) {
                throw new AwardsException($problem, 409);
            }

            if (!$this->windows->closeEarly($editionId, 'nominations', $now->format(DailyWindow::DATETIME_FORMAT),
                (int) $user['id'], (string) $context['reason'])
            ) {
                throw new AwardsException('Nominations have already closed.', 409);
            }

            return [
                'summary' => ['Closed the nominations period early. Voting was not started.'],
                'metadata' => ['award_year' => (int) $edition['award_year'], 'phase' => 'nominations',
                    'reason' => (string) $context['reason']],
            ];
        });
    }

    /** Freezes the counts and ranks every candidate. Idempotent: a second call changes nothing. */
    public function generateSnapshot(int $editionId, array $user, ?DateTimeImmutable $now = null): array {
        return Result::run(function () use ($editionId, $user, $now): array {
            Guard::staff($user);
            $now ??= DailyWindow::now();

            return Database::transaction(function () use ($editionId, $user, $now): array {
                $edition = $this->editions->find($editionId, true);

                if ($edition === null) {
                    throw new AwardsException('Edition not found.', 404);
                }

                EditionService::assertWritable($edition);

                if ($edition['phase'] !== 'nominations') {
                    throw new AwardsException('Rankings can only be generated while the edition is in Nominations.', 409);
                }

                $window = $this->windows->forEdition($editionId)['nominations'] ?? null;

                if ($window === null || $this->windowState($window, $now)['period'] !== 'closed') {
                    throw new AwardsException('Nominations are still open. Rankings are generated once they close.', 409);
                }

                if ($this->snapshots->existsFor($editionId)) {
                    return Result::ok(['already_generated' => true], 'The rankings were already generated.');
                }

                $live = $this->nominations->liveCounts($editionId);
                $categories = 0;
                $candidates = 0;

                foreach ($this->categories->forEdition($editionId) as $category) {
                    if ((int) $category['is_active'] !== 1) {
                        continue;
                    }

                    $rows = $this->potential->forCategory((int) $category['id']);

                    if ($rows === []) {
                        continue;
                    }

                    $limit = $this->limitFor($category, $edition);
                    $totals = [];

                    foreach ($rows as $row) {
                        $totals[(int) $row['id']] = $live[(int) $row['id']]['total'] ?? 0;
                    }

                    $ranked = Ranking::rank($totals, $limit);

                    foreach ($rows as $row) {
                        $id = (int) $row['id'];
                        $this->snapshots->insert([
                            'edition_id' => $editionId, 'category_id' => (int) $category['id'], 'potential_nominee_id' => $id,
                            'nomination_count' => $totals[$id], 'distinct_members' => $live[$id]['members'] ?? 0,
                            'rank_position' => $ranked[$id]['rank'], 'official_limit' => $limit,
                            'qualifies' => $ranked[$id]['qualifies'], 'is_cutoff_tie' => $ranked[$id]['cutoff_tie'],
                            'generated_by' => (int) $user['id'],
                        ]);
                    }

                    $categories++;
                    $candidates += count($rows);
                }

                AuditService::record('anaa.rankings.generated', 'anaa_edition', (string) $editionId, 'success',
                    ['award_year' => (int) $edition['award_year'], 'categories' => $categories, 'candidates' => $candidates],
                    AuditService::actorFrom($user));

                return Result::ok(['categories' => $categories, 'candidates' => $candidates], 'Rankings generated.');
            });
        });
    }

    // =========================================================================
    // Confirming the official nominees (protected by step-up)
    // =========================================================================
    /**
     * Validation only, no writes. Returns what ProtectedChangeService expects:
     * ['errors' => ..., 'reason' => ...] or ['context' => ...].
     *
     * $input['exceptions'] is optional: {categorySlug: {candidates: [potentialNomineeId], reason: string}}.
     * An exception is allowed only for a category with fewer than MIN_NOMINEES qualifying candidates,
     * must add exactly the missing number from that category's shortlist, and needs a reason.
     */
    public function prepareConfirm(int $editionId, array $user, array $input, ?DateTimeImmutable $now = null): array {
        $now ??= DailyWindow::now();
        $fail = static fn (array $errors, string $reason): array => ['errors' => $errors, 'reason' => $reason];

        try {
            Guard::staff($user);
        } catch (AwardsException $e) {
            return $fail(['permission' => $e->getMessage()], 'forbidden');
        }

        $edition = $this->editions->find($editionId);

        if ($edition === null) {
            return $fail(['edition' => 'Edition not found.'], 'not_found');
        }

        $problem = $this->confirmProblem($edition, $now);

        if ($problem !== null) {
            return $fail(['edition' => $problem], 'precondition');
        }

        $byCategory = [];

        foreach ($this->snapshots->forEdition($editionId) as $row) {
            $byCategory[(int) $row['category_id']][] = $row;
        }

        $exceptions = is_array($input['exceptions'] ?? null) ? $input['exceptions'] : [];
        $errors = [];
        $selection = [];
        $slugs = [];
        $exceptionCount = 0;
        $reasons = [];

        foreach ($this->categories->forEdition($editionId) as $category) {
            if ((int) $category['is_active'] !== 1) {
                continue;
            }

            $slug = (string) $category['slug'];
            $slugs[$slug] = true;
            $entries = $byCategory[(int) $category['id']] ?? [];
            $picked = [];

            foreach ($entries as $row) {
                if ((int) $row['qualifies'] === 1) {
                    $picked[] = ['row' => $row, 'source' => 'ranking', 'reason' => null];
                }
            }

            $need = self::MIN_NOMINEES - count($picked);
            $exception = is_array($exceptions[$slug] ?? null) ? $exceptions[$slug] : null;

            if ($need <= 0) {
                $exception === null || $errors[$slug] = 'This category already has enough nominees, so no exception is allowed.';
            } elseif ($exception === null) {
                $errors[$slug] = "{$category['name']} has fewer than " . self::MIN_NOMINEES
                    . " nominated candidates. Add exactly {$need} from its shortlist and give a reason.";
            } else {
                $ids = [];

                foreach (is_array($exception['candidates'] ?? null) ? $exception['candidates'] : [] as $value) {
                    $id = Input::intIn($value, 1, 999999999);
                    $id === null || $ids[$id] = $id;
                }

                $reason = is_string($exception['reason'] ?? null) ? Input::clean($exception['reason']) : '';
                $byId = [];

                foreach ($entries as $row) {
                    $byId[(int) $row['potential_nominee_id']] = $row;
                }

                if (count($ids) !== $need) {
                    $errors[$slug] = "Choose exactly {$need} additional candidate(s).";
                } elseif (mb_strlen($reason) < 10 || mb_strlen($reason) > 500) {
                    $errors[$slug] = 'Give a reason of 10 to 500 characters.';
                } else {
                    foreach ($ids as $id) {
                        if (!isset($byId[$id]) || (int) $byId[$id]['qualifies'] === 1) {
                            $errors[$slug] = "Choose candidates from this category's shortlist that did not already qualify.";
                            break;
                        }

                        $picked[] = ['row' => $byId[$id], 'source' => 'exception', 'reason' => $reason];
                        $exceptionCount++;
                    }

                    $reasons[] = $reason;
                }
            }

            $selection[$slug] = $picked;
        }

        foreach (array_keys($exceptions) as $slug) {
            isset($slugs[(string) $slug]) || $errors[(string) $slug] = 'Unknown category.';
        }

        if ($errors !== []) {
            return $fail($errors, 'validation');
        }

        return ['context' => [
            'edition_id' => $editionId,
            'selection' => $selection,
            'exceptions' => $exceptionCount,
            'reason' => implode(' | ', $reasons),
        ]];
    }

    /**
     * Writes the official nominees and stamps the review. Re-checks everything under the edition
     * lock. Runs inside the transaction ProtectedChangeService opens. Returns the summary and audit
     * metadata that service records, so this method does not audit by itself.
     *
     * @param array<string, mixed> $context from prepareConfirm()
     * @return array{summary: list<string>, metadata: array<string, mixed>}
     */
    public function commitConfirm(array $context, array $user, ?DateTimeImmutable $now = null): array {
        $now ??= DailyWindow::now();

        return Database::transaction(function () use ($context, $user, $now): array {
            $editionId = (int) $context['edition_id'];
            $edition = $this->editions->find($editionId, true);

            if ($edition === null) {
                throw new AwardsException('Edition not found.', 404);
            }

            $problem = $this->confirmProblem($edition, $now);

            if ($problem !== null) {
                throw new AwardsException($problem, 409);
            }

            $nominees = 0;
            $categories = 0;

            foreach ($context['selection'] as $slug => $picked) {
                $category = $this->categories->findBySlug($editionId, (string) $slug);

                if ($category === null) {
                    throw new AwardsException('A category changed during confirmation. Please try again.', 409);
                }

                usort($picked, static fn (array $a, array $b): int
                    => strcmp(mb_strtolower((string) $a['row']['title']), mb_strtolower((string) $b['row']['title']))
                        ?: ((int) $a['row']['potential_nominee_id'] <=> (int) $b['row']['potential_nominee_id']));

                foreach ($picked as $index => $item) {
                    $row = $item['row'];
                    $this->official->insert([
                        'edition_id' => $editionId, 'category_id' => (int) $category['id'], 'entry_id' => (int) $row['entry_id'],
                        'snapshot_id' => (int) $row['id'], 'position' => $index + 1, 'title' => (string) $row['title'],
                        'parent_title' => $row['parent_title'], 'image' => $row['image'],
                        'nomination_count' => (int) $row['nomination_count'], 'distinct_members' => (int) $row['distinct_members'],
                        'rank_position' => (int) $row['rank_position'], 'selection_source' => $item['source'],
                        'exception_reason' => $item['reason'], 'confirmed_by' => (int) $user['id'],
                    ]);
                    $nominees++;
                }

                $categories++;
            }

            if (!$this->windows->confirmReview($editionId, 'nominations', $now->format(DailyWindow::DATETIME_FORMAT), (int) $user['id'])) {
                throw new AwardsException('The official nominees are already confirmed.', 409);
            }

            return [
                'summary' => ["Confirmed {$nominees} official nominees across {$categories} categories."],
                'metadata' => [
                    'award_year' => (int) $edition['award_year'], 'categories' => $categories, 'nominees' => $nominees,
                    'exceptions' => (int) $context['exceptions'], 'reason' => $context['reason'] !== '' ? $context['reason'] : null,
                ],
            ];
        });
    }

    // =========================================================================
    // Opening voting
    // =========================================================================
    /** Nominations to Voting. Validated here, on the server, under the edition lock. */
    public function startVoting(int $editionId, array $user, ?DateTimeImmutable $now = null): array {
        return Result::run(function () use ($editionId, $user, $now): array {
            Guard::staff($user);
            $now ??= DailyWindow::now();

            return Database::transaction(function () use ($editionId, $user, $now): array {
                $edition = $this->editions->find($editionId, true);

                if ($edition === null) {
                    throw new AwardsException('Edition not found.', 404);
                }

                EditionService::assertWritable($edition);

                if ($edition['phase'] === 'voting') {
                    throw new AwardsException('Voting has already started for this edition.', 409);
                }

                $items = $this->buildVotingChecklist($edition, $now);

                if (array_filter($items, static fn (array $i): bool => !$i['passed']) !== []) {
                    throw new AwardsException('The edition is not ready to open voting.', 422, [], ['checklist' => $items]);
                }

                $actor = AuditService::actorFrom($user);

                try {
                    $this->transitions->record($editionId, 'nominations', 'voting', (int) $user['id'], $actor['label'],
                        json_encode($items, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
                } catch (\PDOException $e) {
                    throw (int) ($e->errorInfo[1] ?? 0) === 1062
                        ? new AwardsException('Voting has already started for this edition.', 409) : $e;
                }

                $this->editions->setPhase($editionId, 'voting');
                AuditService::record('anaa.phase.transitioned', 'anaa_edition', (string) $editionId, 'success',
                    ['award_year' => (int) $edition['award_year'], 'from_phase' => 'nominations', 'to_phase' => 'voting'], $actor);

                return Result::ok(['phase' => 'voting', 'checklist' => $items], 'The edition is now in Voting.');
            });
        });
    }

    // =========================================================================
    // Internals
    // =========================================================================
    /** @return list<array{key: string, label: string, passed: bool, detail: ?string}> */
    private function buildVotingChecklist(array $edition, DateTimeImmutable $now): array {
        $editionId = (int) $edition['id'];
        $windows = $this->windows->forEdition($editionId);
        $nominations = $windows['nominations'] ?? null;
        $voting = $windows['voting'] ?? null;
        $items = [];
        $add = static function (string $key, string $label, bool $passed, ?string $detail = null) use (&$items): void {
            $items[] = ['key' => $key, 'label' => $label, 'passed' => $passed, 'detail' => $detail];
        };

        $official = [];

        foreach ($this->official->forEdition($editionId) as $row) {
            $official[(int) $row['category_id']] = ($official[(int) $row['category_id']] ?? 0) + 1;
        }

        $add('phase', 'The edition is in Nominations', $edition['phase'] === 'nominations');
        $add('active', 'This is the active edition', $edition['is_active'] !== null && (int) $edition['is_active'] === 1);
        $add('closed', 'Nominations have closed',
            $nominations !== null && $this->windowState($nominations, $now)['period'] === 'closed');
        $add('rankings', 'The rankings are generated', $this->snapshots->existsFor($editionId));
        $add('nominees', 'The official nominees are confirmed',
            $nominations !== null && $nominations['review_confirmed_at'] !== null && $official !== []);

        foreach ($this->categories->forEdition($editionId) as $category) {
            if ((int) $category['is_active'] !== 1) {
                continue;
            }

            $count = $official[(int) $category['id']] ?? 0;
            $add('category_' . $category['slug'],
                "{$category['name']}: {$count} official nominees (needs at least " . self::MIN_NOMINEES . ')',
                $count >= self::MIN_NOMINEES);
        }

        $add('voting_window', 'The voting period is set and ends in the future',
            $voting !== null && DailyWindow::parse((string) $voting['closes_at']) > $now,
            $voting === null ? 'No voting period has been saved.' : null);
        $add('runoff', 'The runoff rules are saved', $edition['runoff_configured_at'] !== null);

        return $items;
    }

    /** Why the official nominees cannot be confirmed right now, or null. Used before and under the lock. */
    private function confirmProblem(array $edition, DateTimeImmutable $now): ?string {
        if ($edition['phase'] !== 'nominations') {
            return 'Official nominees can only be confirmed while the edition is in Nominations.';
        }

        $window = $this->windows->forEdition((int) $edition['id'])['nominations'] ?? null;

        if ($window === null || $this->windowState($window, $now)['period'] !== 'closed') {
            return 'Nominations are still open.';
        }

        if (!$this->snapshots->existsFor((int) $edition['id'])) {
            return 'Generate the rankings first.';
        }

        return $window['review_confirmed_at'] !== null ? 'The official nominees are already confirmed.' : null;
    }

    /** Why nominations cannot be closed early right now, or null. Used before and under the lock. */
    private function closeEarlyProblem(array $edition, DateTimeImmutable $now): ?string {
        if ($edition['archived_at'] !== null || $edition['phase'] !== 'nominations') {
            return 'Only nominations that are running can be closed early.';
        }

        $window = $this->windows->forEdition((int) $edition['id'])['nominations'] ?? null;

        if ($window === null) {
            return 'There is no nominations period.';
        }

        return match ($this->windowState($window, $now)['period']) {
            'scheduled' => 'Nominations have not opened yet.',
            'closed' => 'Nominations have already closed.',
            default => null,
        };
    }

    /** @param array<string, mixed> $window @return array<string, mixed> */
    private function windowState(array $window, DateTimeImmutable $now): array {
        return DailyWindow::state(
            DailyWindow::parse((string) $window['opens_at']),
            DailyWindow::parse((string) $window['closes_at']),
            empty($window['closed_early_at']) ? null : DailyWindow::parse((string) $window['closed_early_at']),
            $now
        );
    }

    private function limitFor(array $category, array $edition): int {
        return (int) ($category['official_limit'] ?? $edition['default_official_limit']);
    }

    private static function iso(?string $dateTime): ?string {
        return $dateTime === null || $dateTime === '' ? null : DailyWindow::parse($dateTime)->format(self::ISO);
    }
}