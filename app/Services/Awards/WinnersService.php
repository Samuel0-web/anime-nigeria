<?php
declare(strict_types=1);

namespace App\Services\Awards;

use App\Database\Database;
use App\Models\AnaaCategory;
use App\Models\AnaaEdition;
use App\Models\AnaaOfficialNominee;
use App\Models\AnaaPhaseTransition;
use App\Models\AnaaPhaseWindow;
use App\Models\AnaaResults;
use App\Models\AnaaRunoff;
use App\Models\AnaaWinner;
use App\Models\AnaaWinnerResolution;
use App\Services\AnnouncementService;
use App\Services\AuditService;
use DateTimeImmutable;

/**
 * The fallback, results confirmation and winner publishing. Winners are decided by votes only: a winner is
 * (a) the single leader of the original vote, (b) the single leader of the runoff, or (c) for a category
 * still tied after its runoff, the nominee an administrator selected under the admin_selection fallback.
 * Nothing here can override a vote-determined winner, and the database allows one winner per category.
 *
 * Confirmation and publishing are protected: prepare*() validates and writes nothing, commit*() writes inside
 * the transaction ProtectedChangeService opens, and ProtectedChangeService writes the audit row. Recording a
 * fallback selection is a plain audited action; confirming it is protected, so one staff member can do both.
 *
 * $now is injectable only so the clock can be tested; callers outside tests omit it.
 */
final class WinnersService {
    private const ISO = 'Y-m-d\TH:i:s\Z';

    private static ?self $instance = null;

    public function __construct(private AnaaEdition $editions, private AnaaPhaseWindow $windows, private AnaaCategory $categories,
        private AnaaOfficialNominee $official, private AnaaResults $results, private AnaaRunoff $runoffs,
        private AnaaWinnerResolution $resolutions, private AnaaWinner $winners, private AnaaPhaseTransition $transitions
    ) {}

    public static function make(): self {
        $db = Database::connection();

        return self::$instance ??= new self(new AnaaEdition($db), new AnaaPhaseWindow($db), new AnaaCategory($db),
            new AnaaOfficialNominee($db), new AnaaResults($db), new AnaaRunoff($db), new AnaaWinnerResolution($db),
            new AnaaWinner($db), new AnaaPhaseTransition($db));
    }

    // =========================================================================
    // Reading (administrators only)
    // =========================================================================
    /** What stands between the latest revision and confirmation or publishing, per category. */
    public function readiness(int $editionId, ?DateTimeImmutable $now = null): array {
        $now ??= DailyWindow::now();
        $edition = $this->editions->find($editionId);

        if ($edition === null) {
            return Result::fail('Edition not found.', 404);
        }

        $latest = $this->results->latestRevision($editionId);
        $closed = $this->votingClosed($edition, $now);

        if ($latest === null) {
            return Result::ok(['phase' => (string) $edition['phase'], 'voting_closed' => $closed, 'revision' => null,
                'confirmed' => false, 'categories' => [], 'flagged' => [], 'can_confirm' => false, 'can_publish' => false]);
        }

        $assessment = $this->assess($edition, $latest, $now);
        $confirmed = $latest['confirmed_at'] !== null;
        $clear = $assessment['blocked'] === 0;
        $voting = $edition['phase'] === 'voting' && $edition['archived_at'] === null;

        return Result::ok([
            'phase' => (string) $edition['phase'],
            'voting_closed' => $closed,
            'revision' => (int) $latest['revision'],
            'confirmed' => $confirmed,
            'categories' => $assessment['categories'],
            'flagged' => $assessment['flagged'],
            'can_confirm' => $voting && $closed && !$confirmed && $clear,
            'can_publish' => $voting && $confirmed && $clear,
        ]);
    }

    /** The published winners. No vote counts: those stay private in the results tables. */
    public function winners(int $editionId): array {
        $edition = $this->editions->find($editionId);

        if ($edition === null) {
            return Result::fail('Edition not found.', 404);
        }

        return Result::ok([
            'published' => $edition['winners_published_at'] !== null,
            'winners' => array_map(static fn (array $row): array => [
                'category' => ['slug' => (string) $row['category_slug'], 'name' => (string) $row['category_name'], 'accent' => (string) $row['category_accent']],
                'nominee' => [
                    'title' => (string) $row['nominee_title'],
                    'parent_title' => $row['nominee_parent_title'],
                    'image_url' => AnnouncementService::resolveImageUrl($row['nominee_image']),
                ],
                'method' => (string) $row['resolution_method'],
                'year' => (int) $row['award_year'],
            ], $this->winners->forEdition($editionId)),
        ]);
    }

    // =========================================================================
    // The admin_selection fallback
    // =========================================================================
    /**
     * Step 1: record the selection and the mandatory explanation (plain, audited). $input: category (slug),
     * nominee (official nominee id, one of the nominees still tied), reason (10 to 500 characters), revision.
     * Recording again replaces the selection and clears its confirmation.
     */
    public function recordFallback(int $editionId, array $user, array $input, ?DateTimeImmutable $now = null): array {
        return Result::run(function () use ($editionId, $user, $input, $now): array {
            Guard::staff($user);
            $now ??= DailyWindow::now();
            $slug = is_string($input['category'] ?? null) ? strtolower(trim($input['category'])) : '';
            $nominee = Input::intIn($input['nominee'] ?? null, 1, 999999999);
            $revision = Input::intIn($input['revision'] ?? null, 1, 999999999);
            $reason = is_string($input['reason'] ?? null) ? Input::clean($input['reason']) : '';
            $errors = [];

            if (mb_strlen($reason) < 10 || mb_strlen($reason) > 500) {
                $errors['reason'] = 'Give a reason of 10 to 500 characters.';
            }

            if ($nominee === null) {
                $errors['nominee'] = 'Choose one of the nominees still tied.';
            }

            if ($errors !== []) {
                throw new AwardsException('Please fix the highlighted fields.', 422, $errors);
            }

            if ($slug === '' || $revision === null) {
                throw new AwardsException('Refresh the results and try again.', 422);
            }

            return Database::transaction(function () use ($editionId, $user, $slug, $nominee, $revision, $reason, $now): array {
                $edition = $this->editions->find($editionId, true);

                if ($edition === null) {
                    throw new AwardsException('Edition not found.', 404);
                }

                EditionService::assertWritable($edition);
                $plan = $this->fallbackPlan($edition, $slug, $revision, $now);

                if ($plan['error'] !== null) {
                    throw new AwardsException($plan['error'], 409);
                }

                if (!in_array($nominee, $plan['leaders'], true)) {
                    throw new AwardsException('Choose one of the nominees still tied.', 422, ['nominee' => 'Choose one of the nominees still tied.']);
                }

                $this->resolutions->record($editionId, (int) $plan['category']['id'], (int) $plan['latest']['id'], $nominee,
                    $reason, (int) $user['id'], $now->format(DailyWindow::DATETIME_FORMAT));
                AuditService::record('anaa.fallback.recorded', 'anaa_edition', (string) $editionId, 'success', [
                    'award_year' => (int) $edition['award_year'], 'slug' => $slug, 'nominee_id' => $nominee,
                    'revision' => (int) $plan['latest']['revision'], 'reason' => $reason,
                ], AuditService::actorFrom($user));

                return Result::ok(['category' => $slug, 'nominee' => $nominee], 'Selection recorded. Confirm it to finish.');
            });
        });
    }

    /** Step 2 (protected): $input: category (slug), revision. */
    public function prepareConfirmFallback(int $editionId, array $user, array $input, ?DateTimeImmutable $now = null): array {
        $now ??= DailyWindow::now();
        $fail = static fn (array $errors, string $reason): array => ['errors' => $errors, 'reason' => $reason];

        try {
            Guard::staff($user);
        } catch (AwardsException $e) {
            return $fail(['permission' => $e->getMessage()], 'forbidden');
        }

        $slug = is_string($input['category'] ?? null) ? strtolower(trim($input['category'])) : '';
        $revision = Input::intIn($input['revision'] ?? null, 1, 999999999);
        $edition = $this->editions->find($editionId);

        if ($slug === '' || $revision === null || $edition === null) {
            return $fail(['edition' => 'Refresh the results and try again.'], 'validation');
        }

        $problem = $this->confirmFallbackProblem($edition, $slug, $revision, $now);

        return $problem['error'] !== null
            ? $fail(['edition' => $problem['error']], 'precondition')
            : ['context' => ['edition_id' => $editionId, 'category' => $slug, 'revision' => $revision]];
    }

    /** @return array{summary: list<string>, metadata: array<string, mixed>} */
    public function commitConfirmFallback(array $context, array $user, ?DateTimeImmutable $now = null): array {
        $now ??= DailyWindow::now();

        return Database::transaction(function () use ($context, $user, $now): array {
            $edition = $this->editions->find((int) $context['edition_id'], true);

            if ($edition === null) {
                throw new AwardsException('Edition not found.', 404);
            }

            $check = $this->confirmFallbackProblem($edition, (string) $context['category'], (int) $context['revision'], $now);

            if ($check['error'] !== null) {
                throw new AwardsException($check['error'], 409);
            }

            $resolution = $check['resolution'];

            if (!$this->resolutions->confirm((int) $resolution['id'], (int) $user['id'], $now->format(DailyWindow::DATETIME_FORMAT))) {
                throw new AwardsException('This selection is already confirmed.', 409);
            }

            return [
                'summary' => ['Confirmed a winner selection.'],
                'metadata' => ['award_year' => (int) $edition['award_year'], 'slug' => (string) $context['category'],
                    'nominee_id' => (int) $resolution['selected_nominee_id'], 'revision' => (int) $context['revision'],
                    'reason' => (string) $resolution['reason']],
            ];
        });
    }

    // =========================================================================
    // Confirming the results (protected by step-up)
    // =========================================================================
    /**
     * $input: revision (the revision reviewed) and acknowledge (the slug of EVERY flagged category). Refused
     * unless every category has a determined winner, every flagged category is acknowledged, and a runoff
     * that needs review has been kept or voided against this revision.
     */
    public function prepareConfirmResults(int $editionId, array $user, array $input, ?DateTimeImmutable $now = null): array {
        $now ??= DailyWindow::now();
        $fail = static fn (array $errors, string $reason): array => ['errors' => $errors, 'reason' => $reason];

        try {
            Guard::staff($user);
        } catch (AwardsException $e) {
            return $fail(['permission' => $e->getMessage()], 'forbidden');
        }

        $revision = Input::intIn($input['revision'] ?? null, 1, 999999999);
        $edition = $this->editions->find($editionId);

        if ($revision === null || $edition === null) {
            return $fail(['edition' => 'Refresh the results and try again.'], 'validation');
        }

        $acknowledge = self::slugs($input['acknowledge'] ?? []);
        $check = $this->resultsProblems($edition, $revision, $acknowledge, $now);

        return $check['errors'] !== []
            ? $fail($check['errors'], 'precondition')
            : ['context' => ['edition_id' => $editionId, 'revision' => $revision, 'acknowledge' => $acknowledge]];
    }

    /**
     * Stamps the reviewed revision as confirmed. Nothing else changes: no number in any revision is touched.
     *
     * @return array{summary: list<string>, metadata: array<string, mixed>}
     */
    public function commitConfirmResults(array $context, array $user, ?DateTimeImmutable $now = null): array {
        $now ??= DailyWindow::now();

        return Database::transaction(function () use ($context, $user, $now): array {
            $edition = $this->editions->find((int) $context['edition_id'], true);

            if ($edition === null) {
                throw new AwardsException('Edition not found.', 404);
            }

            $check = $this->resultsProblems($edition, (int) $context['revision'], self::slugs($context['acknowledge'] ?? []), $now);

            if ($check['errors'] !== []) {
                throw new AwardsException('The results cannot be confirmed yet.', 409, $check['errors']);
            }

            if (!$this->results->confirmRevision((int) $check['latest']['id'], $now->format(DailyWindow::DATETIME_FORMAT), (int) $user['id'])) {
                throw new AwardsException('These results are already confirmed.', 409);
            }

            return [
                'summary' => ['Confirmed revision ' . (int) $check['latest']['revision'] . '.'],
                'metadata' => ['award_year' => (int) $edition['award_year'], 'revision' => (int) $check['latest']['revision'],
                    'categories' => count($check['assessment']['categories']), 'acknowledged' => count($check['assessment']['flagged']), 'reason' => null],
            ];
        });
    }

    // =========================================================================
    // Publishing the winners (protected by step-up)
    // =========================================================================
    /** $input: revision (the confirmed revision). Refused unless every category has exactly one winner. */
    public function preparePublish(int $editionId, array $user, array $input, ?DateTimeImmutable $now = null): array {
        $now ??= DailyWindow::now();
        $fail = static fn (array $errors, string $reason): array => ['errors' => $errors, 'reason' => $reason];

        try {
            Guard::staff($user);
        } catch (AwardsException $e) {
            return $fail(['permission' => $e->getMessage()], 'forbidden');
        }

        $revision = Input::intIn($input['revision'] ?? null, 1, 999999999);
        $edition = $this->editions->find($editionId);

        if ($revision === null || $edition === null) {
            return $fail(['edition' => 'Refresh the results and try again.'], 'validation');
        }

        $check = $this->publishProblems($edition, $revision, $now);

        return $check['errors'] !== []
            ? $fail($check['errors'], 'precondition')
            : ['context' => ['edition_id' => $editionId, 'revision' => $revision]];
    }

    /**
     * Writes one winner per category (with frozen name, image and category details), records the voting to
     * winners transition and moves the edition to the winners phase. It does not archive.
     *
     * @return array{summary: list<string>, metadata: array<string, mixed>}
     */
    public function commitPublish(array $context, array $user, ?DateTimeImmutable $now = null): array {
        $now ??= DailyWindow::now();

        return Database::transaction(function () use ($context, $user, $now): array {
            $editionId = (int) $context['edition_id'];
            $edition = $this->editions->find($editionId, true);

            if ($edition === null) {
                throw new AwardsException('Edition not found.', 404);
            }

            $check = $this->publishProblems($edition, (int) $context['revision'], $now);

            if ($check['errors'] !== []) {
                throw new AwardsException('The winners cannot be published yet.', 409, $check['errors']);
            }

            $nominees = [];

            foreach ($this->official->forEdition($editionId) as $row) {
                $nominees[(int) $row['id']] = $row;
            }

            $categories = [];

            foreach ($this->categories->forEdition($editionId) as $row) {
                $categories[(int) $row['id']] = $row;
            }

            $methods = [];

            foreach ($check['assessment']['winners'] as $categoryId => $winner) {
                $nominee = $nominees[$winner['nominee']] ?? null;
                $category = $categories[$categoryId] ?? null;

                if ($nominee === null || $category === null) {
                    throw new AwardsException('A winner could not be resolved. Please recalculate.', 409);
                }

                try {
                    $this->winners->insert([
                        'edition_id' => $editionId, 'category_id' => $categoryId, 'official_nominee_id' => $winner['nominee'],
                        'nominee_title' => (string) $nominee['title'], 'nominee_parent_title' => $nominee['parent_title'],
                        'nominee_image' => $nominee['image'], 'category_name' => (string) $category['name'],
                        'category_slug' => (string) $category['slug'], 'category_accent' => (string) $category['accent'],
                        'award_year' => (int) $edition['award_year'], 'resolution_method' => $winner['method'],
                        'revision_id' => (int) $check['latest']['id'], 'created_by' => (int) $user['id'],
                    ]);
                } catch (\PDOException $e) {
                    throw (int) ($e->errorInfo[1] ?? 0) === 1062
                        ? new AwardsException('Winners were already published.', 409) : $e;
                }

                $methods[(string) $category['slug']] = $winner['method'];
            }

            $actor = AuditService::actorFrom($user);

            try {
                $this->transitions->record($editionId, 'voting', 'winners', (int) $user['id'], $actor['label'],
                    json_encode($methods, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            } catch (\PDOException $e) {
                throw (int) ($e->errorInfo[1] ?? 0) === 1062 ? new AwardsException('Winners were already published.', 409) : $e;
            }

            $this->editions->setPhase($editionId, 'winners');
            $this->editions->setWinnersPublished($editionId, $now->format(DailyWindow::DATETIME_FORMAT));

            return [
                'summary' => ['Published ' . count($methods) . ' winners.'],
                'metadata' => ['award_year' => (int) $edition['award_year'], 'revision' => (int) $check['latest']['revision'],
                    'categories' => count($methods), 'reason' => null],
            ];
        });
    }

    // =========================================================================
    // Internals
    // =========================================================================
    private function votingClosed(array $edition, DateTimeImmutable $now): bool {
        $window = $this->windows->forEdition((int) $edition['id'])['voting'] ?? null;

        return $window !== null && PhaseStatus::windowState($window, $now)['period'] === 'closed';
    }

    /** @return array{error: ?string, category: ?array<string, mixed>, latest: ?array<string, mixed>, leaders: list<int>, resolution: ?array<string, mixed>} */
    private function fallbackPlan(array $edition, string $slug, int $revision, DateTimeImmutable $now): array {
        $none = static fn (string $e): array => ['error' => $e, 'category' => null, 'latest' => null, 'leaders' => [], 'resolution' => null];
        $editionId = (int) $edition['id'];

        if ($edition['archived_at'] !== null || $edition['phase'] !== 'voting') {
            return $none('A winner can only be chosen while the edition is in Voting.');
        }

        if (!$this->votingClosed($edition, $now)) {
            return $none('Voting is still open.');
        }

        $latest = $this->results->latestRevision($editionId);

        if ($latest === null) {
            return $none('Calculate the results first.');
        }

        if ((int) $latest['revision'] !== $revision) {
            return $none('The results changed. Refresh and try again.');
        }

        if ($latest['confirmed_at'] !== null) {
            return $none('The results are already confirmed.');
        }

        $category = $this->categories->findBySlug($editionId, $slug);

        if ($category === null || (int) $category['is_active'] !== 1) {
            return $none('Unknown category.');
        }

        $categoryId = (int) $category['id'];
        $row = null;

        foreach ($this->results->categories((int) $latest['id']) as $candidate) {
            (int) $candidate['category_id'] === $categoryId && $row = $candidate;
        }

        $runoff = $this->runoffs->forEdition($editionId)[$categoryId] ?? null;
        $voided = $runoff !== null && $runoff['review_decision'] === 'voided';

        if ($row === null || $runoff === null || !($row['outcome'] === 'runoff_tie' || ($row['outcome'] === 'tie' && $voided))) {
            return $none('This category is not tied after a runoff.');
        }

        if (!$voided && PhaseStatus::windowState($runoff, $now)['period'] !== 'closed') {
            return $none('The runoff is still open.');
        }

        $stage = $voided ? 'original' : 'runoff';
        $leaders = [];

        foreach ($this->results->nominees((int) $latest['id']) as $result) {
            if ((int) $result['category_id'] === $categoryId && $result['stage'] === $stage && (int) $result['rank_position'] === 1) {
                $leaders[] = (int) $result['official_nominee_id'];
            }
        }

        return ['error' => null, 'category' => $category, 'latest' => $latest, 'leaders' => $leaders,
            'resolution' => $this->resolutions->find($editionId, $categoryId)];
    }

    /** @return array{error: ?string, resolution: ?array<string, mixed>} */
    private function confirmFallbackProblem(array $edition, string $slug, int $revision, DateTimeImmutable $now): array {
        $plan = $this->fallbackPlan($edition, $slug, $revision, $now);

        if ($plan['error'] !== null) {
            return ['error' => $plan['error'], 'resolution' => null];
        }

        $resolution = $plan['resolution'];

        if ($resolution === null) {
            return ['error' => 'Record the selection first.', 'resolution' => null];
        }

        if (!in_array((int) $resolution['selected_nominee_id'], $plan['leaders'], true)) {
            return ['error' => 'The selection no longer matches the tied nominees. Record it again.', 'resolution' => null];
        }

        return $resolution['confirmed_at'] !== null
            ? ['error' => 'This selection is already confirmed.', 'resolution' => null]
            : ['error' => null, 'resolution' => $resolution];
    }

    /** @return array{errors: array<string, string>, latest: ?array<string, mixed>, assessment: ?array<string, mixed>} */
    private function resultsProblems(array $edition, int $revision, array $acknowledge, DateTimeImmutable $now): array {
        $none = static fn (string $message): array => ['errors' => ['edition' => $message], 'latest' => null, 'assessment' => null];

        if ($edition['archived_at'] !== null || $edition['phase'] !== 'voting') {
            return $none('Results can only be confirmed while the edition is in Voting.');
        }

        if (!$this->votingClosed($edition, $now)) {
            return $none('Voting is still open.');
        }

        $latest = $this->results->latestRevision((int) $edition['id']);

        if ($latest === null) {
            return $none('Calculate the results first.');
        }

        if ((int) $latest['revision'] !== $revision) {
            return $none('The results changed. Refresh and try again.');
        }

        if ($latest['confirmed_at'] !== null) {
            return $none('These results are already confirmed.');
        }

        $assessment = $this->assess($edition, $latest, $now);
        $errors = [];

        foreach ($assessment['categories'] as $category) {
            $category['blocker'] === null || $errors[(string) $category['slug']] = (string) $category['blocker'];
        }

        if ($acknowledge !== $assessment['flagged']) {
            $errors['acknowledge'] = $assessment['flagged'] === []
                ? 'No category is flagged, so there is nothing to acknowledge.'
                : 'Acknowledge every flagged category: ' . implode(', ', $assessment['flagged']) . '.';
        }

        return ['errors' => $errors, 'latest' => $latest, 'assessment' => $assessment];
    }

    /** @return array{errors: array<string, string>, latest: ?array<string, mixed>, assessment: ?array<string, mixed>} */
    private function publishProblems(array $edition, int $revision, DateTimeImmutable $now): array {
        $none = static fn (string $message): array => ['errors' => ['edition' => $message], 'latest' => null, 'assessment' => null];

        if ($edition['archived_at'] !== null || $edition['phase'] !== 'voting') {
            return $none('Winners can only be published while the edition is in Voting.');
        }

        $latest = $this->results->latestRevision((int) $edition['id']);

        if ($latest === null) {
            return $none('Calculate the results first.');
        }

        if ((int) $latest['revision'] !== $revision) {
            return $none('The results changed. Refresh and try again.');
        }

        if ($latest['confirmed_at'] === null) {
            return $none('Confirm the results first.');
        }

        if ($this->winners->forEdition((int) $edition['id']) !== []) {
            return $none('Winners were already published.');
        }

        $assessment = $this->assess($edition, $latest, $now);
        $errors = [];

        foreach ($assessment['categories'] as $category) {
            $category['blocker'] === null || $errors[(string) $category['slug']] = (string) $category['blocker'];
        }

        if ($errors === [] && ($assessment['categories'] === [] || count($assessment['winners']) !== count($assessment['categories']))) {
            $errors['edition'] = 'Every category needs exactly one winner.';
        }

        return ['errors' => $errors, 'latest' => $latest, 'assessment' => $assessment];
    }

    /**
     * Judges every category of a revision. A winner is derived only from votes, a runoff, or a confirmed
     * fallback selection. Anything else is a blocker with a plain explanation.
     *
     * @return array{categories: list<array<string, mixed>>, flagged: list<string>, winners: array<int, array{nominee: int, method: string}>, blocked: int}
     */
    private function assess(array $edition, array $latest, DateTimeImmutable $now): array {
        $editionId = (int) $edition['id'];
        $names = [];

        foreach ($this->categories->forEdition($editionId) as $row) {
            $names[(int) $row['id']] = $row;
        }

        $nominees = [];
        $hasNominees = [];

        foreach ($this->official->forEdition($editionId) as $row) {
            $nominees[(int) $row['id']] = $row;
            $hasNominees[(int) $row['category_id']] = true;
        }

        $runoffs = $this->runoffs->forEdition($editionId);
        $resolutions = $this->resolutions->forEdition($editionId);
        $leaders = [];

        foreach ($this->results->nominees((int) $latest['id']) as $row) {
            if ((int) $row['rank_position'] === 1) {
                $leaders[(int) $row['category_id']][(string) $row['stage']][] = (int) $row['official_nominee_id'];
            }
        }

        $title = static fn (?int $id): ?string => $id === null ? null : ($nominees[$id]['title'] ?? null);
        $categories = [];
        $flagged = [];
        $winners = [];
        $blocked = 0;
        $seen = [];

        foreach ($this->results->categories((int) $latest['id']) as $row) {
            $categoryId = (int) $row['category_id'];
            $seen[$categoryId] = true;
            $slug = (string) ($names[$categoryId]['slug'] ?? 'category-' . $categoryId);
            $outcome = (string) $row['outcome'];
            $isFlagged = (int) $row['needs_review'] === 1;
            $isFlagged && $flagged[] = $slug;
            $runoff = $runoffs[$categoryId] ?? null;
            $voided = $runoff !== null && $runoff['review_decision'] === 'voided';
            $live = $runoff !== null && !$voided;
            $blocker = null;
            $winner = null;
            $method = null;
            $fallback = null;
            $selection = null;
            $tied = [];

            if ($live && PhaseStatus::windowState($runoff, $now)['period'] !== 'closed') {
                $blocker = 'The runoff is still open.';
            } elseif ($live && !in_array($outcome, ['runoff_winner', 'runoff_tie'], true)) {
                $blocker = 'Calculate the results after the runoff.';
            } elseif (in_array($outcome, ['winner', 'runoff_winner'], true)) {
                $winner = $row['leader_nominee_id'] === null ? null : (int) $row['leader_nominee_id'];
                $method = $outcome === 'winner' ? 'votes' : 'runoff';
                $winner === null && $blocker = 'No winner could be determined.';
            } elseif ($runoff === null) {
                $blocker = 'Tied for first place. Start a runoff.';
            } else {
                // Tied after its runoff (or tied again after a void): the admin_selection fallback decides.
                $tied = $leaders[$categoryId][$live ? 'runoff' : 'original'] ?? [];
                $resolution = $resolutions[$categoryId] ?? null;
                $selection = $resolution !== null && in_array((int) $resolution['selected_nominee_id'], $tied, true)
                    ? [
                        'id' => (int) $resolution['selected_nominee_id'],
                        'title' => $title((int) $resolution['selected_nominee_id']),
                        'reason' => (string) $resolution['reason'],
                    ]
                    : null;

                if ($resolution === null || !in_array((int) $resolution['selected_nominee_id'], $tied, true)) {
                    $fallback = 'none';
                    $blocker = 'Tied after the runoff. Record the fallback selection.';
                } elseif ($resolution['confirmed_at'] === null) {
                    $fallback = 'recorded';
                    $blocker = 'Confirm the fallback selection.';
                } else {
                    $fallback = 'confirmed';
                    $winner = (int) $resolution['selected_nominee_id'];
                    $method = 'admin_selection';
                }
            }

            if ($blocker === null && $live && ($isFlagged || (int) $runoff['needs_review'] === 1)) {
                $decided = $runoff['review_decision'] === 'kept'
                    && (int) $runoff['review_revision_id'] === (int) $latest['id']
                    && (int) $runoff['needs_review'] === 0;

                if (!$decided) {
                    $blocker = 'Keep or void the runoff.';
                }
            }

            if ($blocker !== null) {
                $blocked++;
            } elseif ($winner !== null) {
                $winners[$categoryId] = ['nominee' => $winner, 'method' => (string) $method];
            }

            $categories[] = [
                'category' => ['id' => $categoryId, 'slug' => $slug, 'name' => (string) ($names[$categoryId]['name'] ?? '')],
                'slug' => $slug,
                'outcome' => $outcome,
                'flagged' => $isFlagged,
                'review_note' => $row['review_note'],
                'runoff' => $runoff === null ? null : ['voided' => $voided, 'decision' => $runoff['review_decision'], 'needs_review' => (bool) $runoff['needs_review']],
                'blocker' => $blocker,
                'winner' => $winner === null ? null : ['id' => $winner, 'title' => $title($winner), 'method' => $method],
                'fallback' => $fallback,
                'tied' => array_map(static fn (int $id): array => ['id' => $id, 'title' => $title($id)], $tied),
                'selection' => $selection,
            ];
        }

        foreach ($names as $categoryId => $category) {
            if ((int) $category['is_active'] === 1 && isset($hasNominees[$categoryId]) && !isset($seen[$categoryId])) {
                $blocked++;
                $categories[] = [
                    'category' => ['id' => $categoryId, 'slug' => (string) $category['slug'], 'name' => (string) $category['name']],
                    'slug' => (string) $category['slug'], 'outcome' => 'missing', 'flagged' => false, 'review_note' => null,
                    'runoff' => null, 'blocker' => 'Missing from these results. Recalculate.', 'winner' => null, 'fallback' => null, 'tied' => [],
                ];
            }
        }

        sort($flagged);

        return ['categories' => $categories, 'flagged' => $flagged, 'winners' => $winners, 'blocked' => $blocked];
    }

    /** @return list<string> sorted, de-duplicated, valid slugs */
    private static function slugs(mixed $values): array {
        $out = [];

        foreach (is_array($values) ? $values : [] as $value) {
            if (is_string($value) && preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $value) && strlen($value) <= 60) {
                $out[$value] = $value;
            }
        }

        $out = array_values($out);
        sort($out);

        return $out;
    }
}