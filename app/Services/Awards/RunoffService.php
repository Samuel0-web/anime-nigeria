<?php
declare(strict_types=1);

namespace App\Services\Awards;

use App\Database\Database;
use App\Models\AnaaCategory;
use App\Models\AnaaEdition;
use App\Models\AnaaPhaseWindow;
use App\Models\AnaaResults;
use App\Models\AnaaRunoff;
use App\Models\AnaaVote;
use App\Services\AuditService;
use App\Services\AnnouncementService;
use DateTimeImmutable;

/**
 * Runoffs: starting them (protected), member voting in them, and the keep or void review after a ban
 * (protected). A runoff is never deleted or silently cancelled; runoff votes live in their own table and
 * are never mixed into the original totals. One runoff per category: a repeat tie goes to the fallback.
 *
 * Starting and reviewing follow the protected pattern: prepare*() validates and writes nothing, commit*()
 * writes inside the transaction ProtectedChangeService opens, and ProtectedChangeService writes the audit row.
 *
 * $now is injectable only so the clock can be tested; callers outside tests omit it.
 */
final class RunoffService {
    private const MAX_CATEGORIES = 50;
    private const MAX_ATTEMPTS = 3;
    private const ISO = 'Y-m-d\TH:i:s\Z';

    private static ?self $instance = null;

    public function __construct(private AnaaEdition $editions, private AnaaPhaseWindow $windows, private AnaaCategory $categories,
        private AnaaVote $votes, private AnaaRunoff $runoffs, private AnaaResults $results, private ResultsService $resultsService
    ) {}

    public static function make(): self {
        $db = Database::connection();

        return self::$instance ??= new self(new AnaaEdition($db), new AnaaPhaseWindow($db), new AnaaCategory($db),
            new AnaaVote($db), new AnaaRunoff($db), new AnaaResults($db), ResultsService::make());
    }

    // =========================================================================
    // Starting runoffs (protected by step-up)
    // =========================================================================
    /** $input: reason (10 to 500 characters) and revision (the revision number being reviewed). */
    public function prepareStart(int $editionId, array $user, array $input, ?DateTimeImmutable $now = null): array {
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

        $revision = Input::intIn($input['revision'] ?? null, 1, 999999999);

        if ($revision === null) {
            return $fail(['edition' => 'Refresh the results and try again.'], 'validation');
        }

        $edition = $this->editions->find($editionId);

        if ($edition === null) {
            return $fail(['edition' => 'Edition not found.'], 'not_found');
        }

        $plan = $this->startPlan($edition, $revision, $now);

        return $plan['error'] !== null
            ? $fail(['edition' => $plan['error']], 'precondition')
            : ['context' => ['edition_id' => $editionId, 'reason' => $reason, 'revision' => $revision]];
    }

    /**
     * Runs inside the transaction ProtectedChangeService opens. Every category that is tied for first and has
     * no runoff gets one, starting at 06:00 UTC the next UTC day, for the edition's configured number of days.
     *
     * @return array{summary: list<string>, metadata: array<string, mixed>}
     */
    public function commitStart(array $context, array $user, ?DateTimeImmutable $now = null): array {
        $now ??= DailyWindow::now();

        return Database::transaction(function () use ($context, $user, $now): array {
            $edition = $this->editions->find((int) $context['edition_id'], true);

            if ($edition === null) {
                throw new AwardsException('Edition not found.', 404);
            }

            $plan = $this->startPlan($edition, (int) $context['revision'], $now);

            if ($plan['error'] !== null) {
                throw new AwardsException($plan['error'], 409);
            }

            $first = DailyWindow::parseDay(DailyWindow::dayOf($now))->modify('+1 day')->format(DailyWindow::DAY_FORMAT);
            $days = max(1, (int) $edition['runoff_duration_days']);
            $last = DailyWindow::parseDay($first)->modify('+' . ($days - 1) . ' days')->format(DailyWindow::DAY_FORMAT);
            $period = DailyWindow::periodFromDays($first, $last);

            foreach ($plan['tied'] as $categoryId) {
                $ballot = $plan['ballots'][$categoryId] ?? [];

                if (count($ballot) < 2) {
                    throw new AwardsException('A tied category has fewer than two nominees on its ballot.', 409);
                }

                try {
                    $runoffId = $this->runoffs->create([
                        'edition_id' => (int) $edition['id'], 'category_id' => $categoryId, 'first_day' => $first,
                        'last_day' => $last, 'opens_at' => $period['opens_at'], 'closes_at' => $period['closes_at'],
                        'voter_scope' => (string) $edition['runoff_voter_scope'],
                        'trigger_revision_id' => (int) $plan['latest']['id'], 'started_by' => (int) $user['id'],
                        'start_reason' => (string) $context['reason'],
                    ]);
                } catch (\PDOException $e) {
                    throw (int) ($e->errorInfo[1] ?? 0) === 1062
                        ? new AwardsException('A runoff already exists for one of these categories.', 409) : $e;
                }

                foreach ($ballot as $nominee) {
                    $this->runoffs->addNominee($runoffId, $categoryId, $nominee['id'], $nominee['votes']);
                }
            }

            return [
                'summary' => ['Started runoffs in ' . count($plan['tied']) . ' categories.'],
                'metadata' => ['award_year' => (int) $edition['award_year'], 'categories' => count($plan['tied']),
                    'revision' => (int) $plan['latest']['revision'], 'reason' => (string) $context['reason']],
            ];
        });
    }

    // =========================================================================
    // Keep or void a runoff (protected by step-up)
    // =========================================================================
    /** $input: category (slug), decision ('keep' or 'void'), reason (10 to 500 characters), revision. */
    public function prepareReview(int $editionId, array $user, array $input, ?DateTimeImmutable $now = null): array {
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

        $decision = is_string($input['decision'] ?? null) ? trim($input['decision']) : '';

        if (!in_array($decision, ['keep', 'void'], true)) {
            return $fail(['decision' => 'Choose keep or void.'], 'validation');
        }

        // Voiding writes a new results revision, and only administrators create revisions.
        if ($decision === 'void' && (string) ($user['role'] ?? '') !== 'admin') {
            return $fail(['permission' => 'Only administrators can void a runoff.'], 'forbidden');
        }

        $slug = is_string($input['category'] ?? null) ? strtolower(trim($input['category'])) : '';
        $revision = Input::intIn($input['revision'] ?? null, 1, 999999999);

        if ($slug === '' || $revision === null) {
            return $fail(['edition' => 'Refresh the results and try again.'], 'validation');
        }

        $edition = $this->editions->find($editionId);

        if ($edition === null) {
            return $fail(['edition' => 'Edition not found.'], 'not_found');
        }

        $plan = $this->reviewPlan($edition, $slug, $decision, $revision);

        return $plan['error'] !== null
            ? $fail(['edition' => $plan['error']], 'precondition')
            : ['context' => ['edition_id' => $editionId, 'category' => $slug, 'decision' => $decision, 'reason' => $reason, 'revision' => $revision]];
    }

    /**
     * Records the decision against the latest revision. A void also writes a NEW revision from the original
     * votes alone (reason runoff_voided); the runoff, its ballot and every runoff vote stay as evidence.
     *
     * @return array{summary: list<string>, metadata: array<string, mixed>}
     */
    public function commitReview(array $context, array $user, ?DateTimeImmutable $now = null): array {
        $now ??= DailyWindow::now();

        return Database::transaction(function () use ($context, $user, $now): array {
            $edition = $this->editions->find((int) $context['edition_id'], true);

            if ($edition === null) {
                throw new AwardsException('Edition not found.', 404);
            }

            if ((string) $context['decision'] === 'void' && (string) ($user['role'] ?? '') !== 'admin') {
                throw new AwardsException('Only administrators can void a runoff.', 403);
            }

            $plan = $this->reviewPlan($edition, (string) $context['category'], (string) $context['decision'], (int) $context['revision']);

            if ($plan['error'] !== null) {
                throw new AwardsException($plan['error'], 409);
            }

            $runoff = $plan['runoff'];
            $void = $context['decision'] === 'void';
            $revision = (int) $plan['latest']['revision'];
            $this->runoffs->recordReview((int) $runoff['id'], $void ? 'voided' : 'kept', (string) $context['reason'],
                (int) $user['id'], $now->format(DailyWindow::DATETIME_FORMAT), (int) $plan['latest']['id']);

            if ($void) {
                $made = $this->resultsService->computeRevision($edition, 'runoff_voided', (int) $user['id'], null, $now);
                $this->runoffs->setReviewRevision((int) $runoff['id'], $made['revision_id']);
                $revision = $made['revision'];
            }

            return [
                'summary' => [$void ? 'Voided a runoff. New results were calculated from the original votes.' : 'Kept a runoff after review.'],
                'metadata' => ['award_year' => (int) $edition['award_year'], 'slug' => (string) $context['category'],
                    'decision' => (string) $context['decision'], 'revision' => $revision, 'reason' => (string) $context['reason']],
            ];
        });
    }

    // =========================================================================
    // Member voting in a runoff
    // =========================================================================
    /**
     * @param array<string, mixed> $user the authenticated member's users row
     * @param mixed $votes {categorySlug: officialNomineeId}
     */
    public function submit(array $user, mixed $votes, ?DateTimeImmutable $now = null): array {
        return Result::run(function () use ($user, $votes, $now): array {
            $now ??= DailyWindow::now();
            Participation::assertMember($user, $now);
            $requested = $this->parse($votes);
            $attempt = 0;

            while (true) {
                try {
                    return Database::transaction(fn (): array => $this->record($user, $requested, $now));
                } catch (\PDOException $e) {
                    $code = (int) ($e->errorInfo[1] ?? 0);

                    if (!in_array($code, [1205, 1213], true) || ++$attempt >= self::MAX_ATTEMPTS) {
                        throw $e;
                    }

                    usleep(random_int(20000, 80000) * $attempt);
                }
            }
        });
    }

    /** What the member page needs: each live runoff with its window, ballot, and what this member did today. */
    public function status(array $user, ?DateTimeImmutable $now = null): array {
        $now ??= DailyWindow::now();
        $day = DailyWindow::dayOf($now);
        $edition = $this->editions->active();

        if ($edition === null || $edition['phase'] !== 'voting') {
            return Result::ok(['edition' => null, 'day' => $day, 'runoffs' => []]);
        }

        $editionId = (int) $edition['id'];
        $userId = (int) $user['id'];
        $today = [];

        foreach ($this->runoffs->votesForUserDay($editionId, $userId, $day) as $row) {
            $today[(int) $row['runoff_id']] = (int) $row['official_nominee_id'];
        }

        $names = [];

        foreach ($this->categories->forEdition($editionId) as $category) {
            $names[(int) $category['id']] = $category;
        }

        $list = [];

        foreach ($this->runoffs->forEdition($editionId) as $categoryId => $runoff) {
            if ($runoff['review_decision'] === 'voided' || !isset($names[$categoryId])) {
                continue;
            }

            $state = PhaseStatus::windowState($runoff, $now);
            $eligible = $runoff['voter_scope'] !== 'original_voters' || $this->votes->hasVoted($editionId, $categoryId, $userId);
            $list[] = [
                'slug' => (string) $names[$categoryId]['slug'],
                'name' => (string) $names[$categoryId]['name'],
                'voter_scope' => (string) $runoff['voter_scope'],
                'eligible' => $eligible,
                'accepting' => $eligible && $state['accepting'],
                'period' => $state['period'],
                'next_opens_at' => $state['next_opens_at'],
                'window_closes_at' => $state['window_closes_at'],
                'voted_today' => $today[(int) $runoff['id']] ?? null,
                'ballot' => array_map(static fn (array $row): array => [
                    'id' => (int) $row['id'],
                    'title' => (string) $row['title'],
                    'parent_title' => $row['parent_title'],
                    'image_url' => AnnouncementService::resolveImageUrl($row['image']),
                ], $this->runoffs->ballot((int) $runoff['id'])),
            ];
        }

        return Result::ok(['edition' => ['id' => $editionId, 'year' => (int) $edition['award_year']], 'day' => $day, 'runoffs' => $list]);
    }

    // =========================================================================
    // Reading (administrators only)
    // =========================================================================
    public function view(int $editionId, ?DateTimeImmutable $now = null): array {
        $now ??= DailyWindow::now();
        $edition = $this->editions->find($editionId);

        if ($edition === null) {
            return Result::fail('Edition not found.', 404);
        }

        $names = [];

        foreach ($this->categories->forEdition($editionId) as $category) {
            $names[(int) $category['id']] = $category;
        }

        $items = [];

        foreach ($this->runoffs->forEdition($editionId) as $categoryId => $runoff) {
            $tally = $this->runoffs->tally((int) $runoff['id']);
            $items[] = [
                'category' => ['id' => $categoryId, 'slug' => (string) ($names[$categoryId]['slug'] ?? ''), 'name' => (string) ($names[$categoryId]['name'] ?? '')],
                'first_day' => (string) $runoff['first_day'],
                'last_day' => (string) $runoff['last_day'],
                'window' => PhaseStatus::windowState($runoff, $now),
                'voter_scope' => (string) $runoff['voter_scope'],
                'start_reason' => (string) $runoff['start_reason'],
                'needs_review' => (bool) $runoff['needs_review'],
                'review_note' => $runoff['review_note'],
                'decision' => $runoff['review_decision'],
                'ballot' => array_map(static fn (array $row): array => [
                    'id' => (int) $row['id'],
                    'title' => (string) $row['title'],
                    'original_votes' => (int) $row['original_votes'],
                    'runoff_votes' => $tally[(int) $row['id']]['votes'] ?? 0,
                    'runoff_voters' => $tally[(int) $row['id']]['voters'] ?? 0,
                ], $this->runoffs->ballot((int) $runoff['id'])),
            ];
        }

        return Result::ok(['runoffs' => $items]);
    }

    // =========================================================================
    // Internals
    // =========================================================================
    /** @return array{error: ?string, tied: list<int>, latest: ?array<string, mixed>, ballots: array<int, list<array{id: int, votes: int}>>} */
    private function startPlan(array $edition, int $revision, DateTimeImmutable $now): array {
        $none = static fn (string $error): array => ['error' => $error, 'tied' => [], 'latest' => null, 'ballots' => []];
        $editionId = (int) $edition['id'];

        if ($edition['archived_at'] !== null || $edition['phase'] !== 'voting') {
            return $none('Runoffs can only be started while the edition is in Voting.');
        }

        if ($edition['runoff_configured_at'] === null) {
            return $none('The runoff rules have not been saved.');
        }

        $window = $this->windows->forEdition($editionId)['voting'] ?? null;

        if ($window === null || PhaseStatus::windowState($window, $now)['period'] !== 'closed') {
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

        $runoffs = $this->runoffs->forEdition($editionId);
        $tied = [];

        foreach ($this->results->categories((int) $latest['id']) as $row) {
            if ($row['outcome'] === 'tie' && !isset($runoffs[(int) $row['category_id']])) {
                $tied[] = (int) $row['category_id'];
            }
        }

        if ($tied === []) {
            return $none('No category is tied without a runoff.');
        }

        $ballots = [];

        foreach ($this->results->nominees((int) $latest['id']) as $row) {
            if ($row['stage'] === 'original' && (int) $row['rank_position'] === 1 && in_array((int) $row['category_id'], $tied, true)) {
                $ballots[(int) $row['category_id']][] = ['id' => (int) $row['official_nominee_id'], 'votes' => (int) $row['votes']];
            }
        }

        return ['error' => null, 'tied' => $tied, 'latest' => $latest, 'ballots' => $ballots];
    }

    /** @return array{error: ?string, runoff: ?array<string, mixed>, latest: ?array<string, mixed>} */
    private function reviewPlan(array $edition, string $slug, string $decision, int $revision): array {
        $none = static fn (string $error): array => ['error' => $error, 'runoff' => null, 'latest' => null];
        $editionId = (int) $edition['id'];

        if ($edition['archived_at'] !== null || $edition['phase'] !== 'voting') {
            return $none('Runoffs can only be reviewed while the edition is in Voting.');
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

        $runoff = $this->runoffs->forEdition($editionId)[(int) $category['id']] ?? null;

        if ($runoff === null) {
            return $none('This category has no runoff.');
        }

        if ($runoff['review_decision'] === 'voided') {
            return $none('This runoff was already voided.');
        }

        if ($decision === 'void') {
            $leaders = 0;

            foreach ($this->results->nominees((int) $latest['id']) as $row) {
                if ((int) $row['category_id'] === (int) $category['id'] && $row['stage'] === 'original' && (int) $row['rank_position'] === 1) {
                    $leaders++;
                }
            }

            if ($leaders !== 1) {
                return $none('A runoff can only be voided when the original results show a single leader.');
            }
        }

        return ['error' => null, 'runoff' => $runoff, 'latest' => $latest];
    }

    /** @return array<string, ?int> slug => nominee id (null when the id was not a valid number) */
    private function parse(mixed $votes): array {
        if (!is_array($votes) || $votes === [] || array_is_list($votes)) {
            throw new AwardsException('Choose a nominee in at least one category.', 422);
        }

        if (count($votes) > self::MAX_CATEGORIES) {
            throw new AwardsException('Too many categories in one request.', 422);
        }

        $out = [];

        foreach ($votes as $slug => $nominee) {
            $slug = (string) $slug;

            if (strlen($slug) > 60 || !preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $slug)) {
                throw new AwardsException('Invalid category.', 422);
            }

            $out[$slug] = Input::intIn($nominee, 1, 999999999);
        }

        return $out;
    }

    private function record(array $user, array $requested, DateTimeImmutable $now): array {
        // A shared lock on the edition row: an admin transition (FOR UPDATE) waits for us.
        $edition = $this->editions->activeShared();

        if ($edition === null || $edition['phase'] !== 'voting') {
            throw new AwardsException('Runoff voting is not open.', 409);
        }

        $editionId = (int) $edition['id'];
        $userId = (int) $user['id'];
        $standing = $this->votes->memberStanding($userId);

        if ($standing === null) {
            throw new AwardsException('Your account cannot take part in the awards.', 403);
        }

        Participation::assertMember($standing, $now); // re-checked under the lock, so a fresh ban is seen
        $day = DailyWindow::dayOf($now);
        $bySlug = [];

        foreach ($this->categories->forEdition($editionId) as $category) {
            if ((int) $category['is_active'] === 1) {
                $bySlug[(string) $category['slug']] = $category;
            }
        }

        $runoffs = $this->runoffs->forEdition($editionId);
        $results = [];
        $ordered = [];

        foreach ($requested as $slug => $nomineeId) {
            $category = $bySlug[$slug] ?? null;
            $runoff = $category === null ? null : ($runoffs[(int) $category['id']] ?? null);

            if ($category === null) {
                $results[$slug] = self::outcome('invalid', null, 'That category is not available.');
            } elseif ($runoff === null) {
                $results[$slug] = self::outcome('invalid', null, 'There is no runoff in this category.');
            } elseif ($runoff['review_decision'] === 'voided') {
                $results[$slug] = self::outcome('invalid', null, 'This runoff is no longer running.');
            } else {
                $ordered[] = [$runoff, $category, $slug, $nomineeId];
            }
        }

        // Always in ascending runoff order, so two parallel requests cannot deadlock each other.
        usort($ordered, static fn (array $a, array $b): int => (int) $a[0]['id'] <=> (int) $b[0]['id']);
        $counts = ['accepted' => 0, 'duplicate' => 0, 'locked' => 0, 'closed' => 0];
        $next = null;

        foreach ($ordered as [$runoff, $category, $slug, $nomineeId]) {
            $state = PhaseStatus::windowState($runoff, $now);

            if (!$state['accepting']) {
                $results[$slug] = self::outcome('closed', null, match ($state['period']) {
                    'scheduled' => 'This runoff has not opened yet.',
                    'closed' => 'This runoff has closed.',
                    default => 'This runoff reopens every day at 06:00 UTC.',
                });
                $counts['closed']++;

                if ($state['next_opens_at'] !== null && ($next === null || $state['next_opens_at'] < $next)) {
                    $next = $state['next_opens_at'];
                }

                continue;
            }

            if ($nomineeId === null) {
                $results[$slug] = self::outcome('invalid', null, 'Choose a nominee.');
                continue;
            }

            if ($runoff['voter_scope'] === 'original_voters' && !$this->votes->hasVoted($editionId, (int) $category['id'], $userId)) {
                $results[$slug] = self::outcome('invalid', null, 'Only members who voted in this category can vote in its runoff.');
                continue;
            }

            $ballot = array_map('intval', array_column($this->runoffs->ballot((int) $runoff['id']), 'id'));

            if (!in_array($nomineeId, $ballot, true)) {
                $results[$slug] = self::outcome('invalid', null, 'That nominee is not on the runoff ballot.');
                continue;
            }

            try {
                $this->runoffs->insertVote($editionId, (int) $runoff['id'], $nomineeId, $userId, $day);
                $results[$slug] = self::outcome('accepted', $nomineeId, 'Vote recorded.');
                $counts['accepted']++;
            } catch (\PDOException $e) {
                if ((int) ($e->errorInfo[1] ?? 0) !== 1062) {
                    throw $e;
                }

                $existing = $this->runoffs->findVoteDay((int) $runoff['id'], $userId, $day);
                $current = $existing === null ? null : (int) $existing['official_nominee_id'];

                if ($current === $nomineeId) {
                    $results[$slug] = self::outcome('duplicate', $current, 'You already voted for this nominee today.');
                    $counts['duplicate']++;
                } else {
                    $results[$slug] = self::outcome('locked', $current, 'You have already voted in this runoff today.');
                    $counts['locked']++;
                }
            }
        }

        $final = [];

        foreach (array_keys($requested) as $slug) {
            $final[$slug] = $results[$slug];
        }

        $data = ['day' => $day, 'results' => $final, 'next_opens_at' => $next];

        if ($counts['accepted'] + $counts['duplicate'] === 0) {
            throw new AwardsException('No votes were recorded.', $counts['locked'] + $counts['closed'] > 0 ? 409 : 422, [], $data);
        }

        return Result::ok($data + ['accepted' => $counts['accepted']],
            $counts['accepted'] > 0 ? 'Your votes were recorded.' : 'Your votes were already recorded today.');
    }

    /** @return array{status: string, nominee: ?int, message: string} */
    private static function outcome(string $status, ?int $nominee, string $message): array {
        return ['status' => $status, 'nominee' => $nominee, 'message' => $message];
    }

    // =========================================================================
    // Closing runoffs early (protected by step-up)
    // =========================================================================
    /**
     * One category. $input: category (slug) and reason (10 to 500 characters). Validation only, no writes.
     * Closing early never calculates results and never changes the phase.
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

        $slug = is_string($input['category'] ?? null) ? strtolower(trim($input['category'])) : '';
        $edition = $this->editions->find($editionId);

        if ($slug === '' || $edition === null) {
            return $fail(['edition' => 'Refresh the page and try again.'], 'validation');
        }

        $found = $this->closableRunoff($edition, $slug, $now);

        return $found['error'] !== null
            ? $fail(['edition' => $found['error']], 'precondition')
            : ['context' => ['edition_id' => $editionId, 'category' => $slug, 'reason' => $reason]];
    }

    /**
     * Runs inside the transaction ProtectedChangeService opens. Re-checks under the edition lock.
     *
     * @return array{summary: list<string>, metadata: array<string, mixed>}
     */
    public function commitCloseEarly(array $context, array $user, ?DateTimeImmutable $now = null): array {
        $now ??= DailyWindow::now();

        return Database::transaction(function () use ($context, $user, $now): array {
            $edition = $this->editions->find((int) $context['edition_id'], true);

            if ($edition === null) {
                throw new AwardsException('Edition not found.', 404);
            }

            $found = $this->closableRunoff($edition, (string) $context['category'], $now);

            if ($found['error'] !== null) {
                throw new AwardsException($found['error'], 409);
            }

            if (!$this->runoffs->closeEarly((int) $found['runoff']['id'], $now->format(DailyWindow::DATETIME_FORMAT),
                (int) $user['id'], (string) $context['reason'])
            ) {
                throw new AwardsException('This runoff has already closed.', 409);
            }

            return [
                'summary' => ['Closed a runoff early. Results were not calculated or confirmed.'],
                'metadata' => ['award_year' => (int) $edition['award_year'], 'slug' => (string) $context['category'],
                    'reason' => (string) $context['reason']],
            ];
        });
    }

    /** Every runoff that is open right now. $input: reason (10 to 500 characters), one reason for all. */
    public function prepareCloseAllEarly(int $editionId, array $user, array $input, ?DateTimeImmutable $now = null): array {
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

        return $this->openRunoffs($edition, $now) === []
            ? $fail(['edition' => 'No runoff is open right now.'], 'precondition')
            : ['context' => ['edition_id' => $editionId, 'reason' => $reason]];
    }

    /**
     * Closes each open runoff and writes one audit row per category. ProtectedChangeService then adds
     * the summary row for the whole action.
     *
     * @return array{summary: list<string>, metadata: array<string, mixed>}
     */
    public function commitCloseAllEarly(array $context, array $user, ?DateTimeImmutable $now = null): array {
        $now ??= DailyWindow::now();

        return Database::transaction(function () use ($context, $user, $now): array {
            $editionId = (int) $context['edition_id'];
            $edition = $this->editions->find($editionId, true);

            if ($edition === null) {
                throw new AwardsException('Edition not found.', 404);
            }

            $open = $this->openRunoffs($edition, $now);

            if ($open === []) {
                throw new AwardsException('No runoff is open right now.', 409);
            }

            $actor = AuditService::actorFrom($user);
            $slugs = [];

            foreach ($open as $item) {
                if (!$this->runoffs->closeEarly((int) $item['runoff']['id'], $now->format(DailyWindow::DATETIME_FORMAT),
                    (int) $user['id'], (string) $context['reason'])
                ) {
                    throw new AwardsException('A runoff has already closed.', 409);
                }

                AuditService::record('anaa.runoff.closed_early', 'anaa_edition', (string) $editionId, 'success', [
                    'award_year' => (int) $edition['award_year'], 'slug' => $item['slug'], 'reason' => (string) $context['reason'],
                ], $actor);
                $slugs[] = $item['slug'];
            }

            return [
                'summary' => ['Closed ' . count($slugs) . ' runoff(s) early. Results were not calculated or confirmed.'],
                'metadata' => ['award_year' => (int) $edition['award_year'], 'categories' => count($slugs),
                    'slugs' => implode(',', $slugs), 'reason' => (string) $context['reason']],
            ];
        });
    }

    /** Why this runoff cannot be closed early right now, or null. Used before and under the lock. */
    private function closeEarlyProblem(array $edition, ?array $runoff, DateTimeImmutable $now): ?string {
        if ($edition['archived_at'] !== null || $edition['phase'] !== 'voting') {
            return 'Only runoffs that are running can be closed early.';
        }

        if ($runoff === null) {
            return 'This category has no runoff.';
        }

        if ($runoff['review_decision'] === 'voided') {
            return 'This runoff was voided.';
        }

        return match (PhaseStatus::windowState($runoff, $now)['period']) {
            'scheduled' => 'This runoff has not opened yet.',
            'closed' => 'This runoff has already closed.',
            default => null,
        };
    }

    /** @return array{error: ?string, runoff: ?array<string, mixed>} */
    private function closableRunoff(array $edition, string $slug, DateTimeImmutable $now): array {
        $editionId = (int) $edition['id'];
        $category = $this->categories->findBySlug($editionId, $slug);

        if ($category === null) {
            return ['error' => 'Unknown category.', 'runoff' => null];
        }

        $runoff = $this->runoffs->forEdition($editionId)[(int) $category['id']] ?? null;
        $error = $this->closeEarlyProblem($edition, $runoff, $now);

        return ['error' => $error, 'runoff' => $error === null ? $runoff : null];
    }

    /** @return list<array{slug: string, runoff: array<string, mixed>}> the runoffs that can be closed now */
    private function openRunoffs(array $edition, DateTimeImmutable $now): array {
        $editionId = (int) $edition['id'];
        $slugs = [];

        foreach ($this->categories->forEdition($editionId) as $category) {
            $slugs[(int) $category['id']] = (string) $category['slug'];
        }

        $open = [];

        foreach ($this->runoffs->forEdition($editionId) as $categoryId => $runoff) {
            if ($this->closeEarlyProblem($edition, $runoff, $now) === null) {
                $open[] = ['slug' => $slugs[$categoryId] ?? 'category-' . $categoryId, 'runoff' => $runoff];
            }
        }

        return $open;
    }
}