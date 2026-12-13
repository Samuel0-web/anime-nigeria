<?php
declare(strict_types=1);

namespace App\Services\Awards;

use App\Database\Database;
use App\Models\AnaaCategory;
use App\Models\AnaaEdition;
use App\Models\AnaaOfficialNominee;
use App\Models\AnaaPhaseWindow;
use App\Models\AnaaVote;
use DateTimeImmutable;

/**
 * Member voting. Every rule is enforced here and in the database, never in the browser: an account that
 * may take part (re-checked inside the transaction), the active edition in Voting with the period
 * accepting right now (UTC, 06:00 to 00:00), a nominee that really is on the chosen category's ballot,
 * and one vote per category per UTC day (UNIQUE key). Categories are judged independently, so voting in
 * one never locks another. Closing voting early is a protected action (prepare/commit, called through
 * ProtectedChangeService) and never calculates or confirms results.
 *
 * $now is injectable only so the clock can be tested; callers outside tests omit it.
 */
final class VotingService {
    private const MAX_CATEGORIES = 50;
    private const MAX_ATTEMPTS = 3;
    private const ISO = 'Y-m-d\TH:i:s\Z';

    private static ?self $instance = null;

    public function __construct(private AnaaEdition $editions, private AnaaPhaseWindow $windows,
        private AnaaCategory $categories, private AnaaOfficialNominee $official, private AnaaVote $votes
    ) {}

    public static function make(): self {
        $db = Database::connection();

        return self::$instance ??= new self(new AnaaEdition($db), new AnaaPhaseWindow($db), new AnaaCategory($db),
            new AnaaOfficialNominee($db), new AnaaVote($db));
    }

    // =========================================================================
    // Member voting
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

                    // Deadlock or lock wait timeout: the transaction was rolled back, so it is safe to retry.
                    if (!in_array($code, [1205, 1213], true) || ++$attempt >= self::MAX_ATTEMPTS) {
                        throw $e;
                    }

                    usleep(random_int(20000, 80000) * $attempt);
                }
            }
        });
    }

    /** What the member page needs: the window, and which categories are locked for this member today. */
    public function status(array $user, ?DateTimeImmutable $now = null): array {
        $now ??= DailyWindow::now();
        $day = DailyWindow::dayOf($now);
        $edition = $this->editions->active();

        if ($edition === null) {
            return Result::ok(['edition' => null, 'window' => null, 'day' => $day, 'voted_today' => []]);
        }

        $editionId = (int) $edition['id'];
        $phase = (string) $edition['phase'];
        $windows = $this->windows->forEdition($editionId);
        $derived = PhaseStatus::derive($phase, in_array($phase, ['nominations', 'voting'], true) ? ($windows[$phase] ?? null) : null, $now);
        $slugs = [];

        foreach ($this->categories->forEdition($editionId) as $category) {
            $slugs[(int) $category['id']] = (string) $category['slug'];
        }

        $voted = [];

        foreach ($this->votes->forUserDay($editionId, (int) $user['id'], $day) as $row) {
            $slug = $slugs[(int) $row['category_id']] ?? null;
            $slug === null || $voted[$slug] = (int) $row['official_nominee_id'];
        }

        return Result::ok([
            'edition' => ['id' => $editionId, 'year' => (int) $edition['award_year'], 'phase' => $phase, 'status' => $derived['status']],
            'window' => $derived['window'],
            'day' => $day,
            'voted_today' => $voted,
        ]);
    }

    /**
     * The member's own most recent saved vote in each category of the running edition, for their vote card:
     * category slug => official nominee id. Only while the edition is in the voting phase (which includes its runoffs). Never includes
     * runoff votes, counts, or anyone else's votes.
     *
     * @param array<string, mixed> $user the authenticated member's users row
     * @return array<string, int>
     */
    public function latest(array $user): array {
        $edition = $this->editions->active();

        if ($edition === null || (string) $edition['phase'] !== 'voting') {
            return [];
        }

        $editionId = (int) $edition['id'];
        $slugs = [];

        foreach ($this->categories->forEdition($editionId) as $category) {
            $slugs[(int) $category['id']] = (string) $category['slug'];
        }

        $latest = [];

        foreach ($this->votes->latestForUser($editionId, (int) $user['id']) as $row) {
            $slug = $slugs[(int) $row['category_id']] ?? null;
            $slug === null || $latest[$slug] = (int) $row['official_nominee_id'];
        }

        return $latest;
    }

    // =========================================================================
    // Closing voting early (protected by step-up)
    // =========================================================================
    /**
     * Validation only, no writes. Closing early ends the voting period now and needs a reason of 10 to 500
     * characters. It never calculates or confirms results and never changes the phase. Returns what
     * ProtectedChangeService expects.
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

            if (!$this->windows->closeEarly($editionId, 'voting', $now->format(DailyWindow::DATETIME_FORMAT),
                (int) $user['id'], (string) $context['reason'])
            ) {
                throw new AwardsException('Voting has already closed.', 409);
            }

            return [
                'summary' => ['Closed the voting period early. Results were not calculated or confirmed.'],
                'metadata' => ['award_year' => (int) $edition['award_year'], 'phase' => 'voting',
                    'reason' => (string) $context['reason']],
            ];
        });
    }

    // =========================================================================
    // Reading (administrators only)
    // =========================================================================
    /**
     * The Voting tab: the voting period, whether it can be closed early, and per category how many votes and
     * distinct voters there are so far. Totals only: no nominee's count is shown while voting runs.
     */
    public function overview(int $editionId, ?DateTimeImmutable $now = null): array {
        $now ??= DailyWindow::now();
        $edition = $this->editions->find($editionId);

        if ($edition === null) {
            return Result::fail('Edition not found.', 404);
        }

        $window = $this->windows->forEdition($editionId)['voting'] ?? null;
        $presented = $window === null ? null : EditionService::presentWindow($window, $now);
        $tally = $this->votes->tally($editionId);
        $totals = $this->votes->categoryTotals($editionId);
        $byCategory = [];

        foreach ($this->official->forEdition($editionId) as $nominee) {
            $category = (int) $nominee['category_id'];
            $byCategory[$category]['nominees'] = ($byCategory[$category]['nominees'] ?? 0) + 1;
            $byCategory[$category]['votes'] = ($byCategory[$category]['votes'] ?? 0) + ($tally[(int) $nominee['id']]['votes'] ?? 0);
        }

        $categories = [];

        foreach ($this->categories->forEdition($editionId) as $category) {
            $id = (int) $category['id'];

            if ((int) $category['is_active'] !== 1 || !isset($byCategory[$id])) {
                continue;
            }

            $categories[] = [
                'category' => ['id' => $id, 'slug' => (string) $category['slug'], 'name' => (string) $category['name']],
                'nominees' => $byCategory[$id]['nominees'],
                'votes' => $byCategory[$id]['votes'],
                'voters' => (int) ($totals[$id]['voters'] ?? 0),
            ];
        }

        return Result::ok([
            'phase' => (string) $edition['phase'],
            'window' => $presented,
            'closed' => ($presented['state']['period'] ?? null) === 'closed',
            'can_close_early' => $this->closeEarlyProblem($edition, $now) === null,
            'categories' => $categories,
        ]);
    }

    // =========================================================================
    // Internals
    // =========================================================================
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
            $slug = (string) $slug; // an all-digit slug becomes an int array key

            if (strlen($slug) > 60 || !preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $slug)) {
                throw new AwardsException('Invalid category.', 422);
            }

            $out[$slug] = Input::intIn($nominee, 1, 999999999);
        }

        return $out;
    }

    /** One attempt, inside a transaction. Throws for failures that apply to the whole request. */
    private function record(array $user, array $requested, DateTimeImmutable $now): array {
        // A shared lock on the edition row: an admin transition (FOR UPDATE) waits for us.
        $edition = $this->editions->activeShared();

        if ($edition === null) {
            throw new AwardsException('Voting is not open.', 409);
        }

        $editionId = (int) $edition['id'];
        $state = Participation::assertOpen($edition, $this->windows->forEdition($editionId)['voting'] ?? null, 'voting', $now);
        $userId = (int) $user['id'];
        $standing = $this->votes->memberStanding($userId);

        if ($standing === null) {
            throw new AwardsException('Your account cannot take part in the awards.', 403);
        }

        // Re-checked here, under the lock: a ban that committed after the request began is seen.
        Participation::assertMember($standing, $now);
        $day = DailyWindow::dayOf($now);
        $bySlug = [];

        foreach ($this->categories->forEdition($editionId) as $category) {
            if ((int) $category['is_active'] === 1) {
                $bySlug[(string) $category['slug']] = $category;
            }
        }

        $results = [];
        $ordered = [];

        foreach ($requested as $slug => $nomineeId) {
            isset($bySlug[$slug])
                ? $ordered[] = [$bySlug[$slug], $slug, $nomineeId]
                : $results[$slug] = self::outcome('invalid', null, 'That category is not available.');
        }

        // Always lock in ascending category order, so two parallel requests cannot deadlock each other.
        usort($ordered, static fn (array $a, array $b): int => (int) $a[0]['id'] <=> (int) $b[0]['id']);
        $counts = ['accepted' => 0, 'duplicate' => 0, 'locked' => 0];

        foreach ($ordered as [$category, $slug, $nomineeId]) {
            $categoryId = (int) $category['id'];

            if ($nomineeId === null) {
                $results[$slug] = self::outcome('invalid', null, 'Choose a nominee.');
                continue;
            }

            if ($this->official->findInCategory($categoryId, $nomineeId) === null) {
                $results[$slug] = self::outcome('invalid', null, "That nominee is not on this category's ballot.");
                continue;
            }

            try {
                $this->votes->insert($editionId, $categoryId, $nomineeId, $userId, $day);
                $results[$slug] = self::outcome('accepted', $nomineeId, 'Vote recorded.');
                $counts['accepted']++;
            } catch (\PDOException $e) {
                if ((int) ($e->errorInfo[1] ?? 0) !== 1062) {
                    throw $e;
                }

                // The failed INSERT rolled back by itself; the transaction carries on with the next category.
                $existing = $this->votes->findDay($editionId, $categoryId, $userId, $day);
                $current = $existing === null ? null : (int) $existing['official_nominee_id'];

                if ($current === $nomineeId) {
                    $results[$slug] = self::outcome('duplicate', $current, 'You already voted for this nominee today.');
                    $counts['duplicate']++;
                } else {
                    $results[$slug] = self::outcome('locked', $current, 'You have already voted in this category today.');
                    $counts['locked']++;
                }
            }
        }

        $final = [];

        foreach (array_keys($requested) as $slug) {
            $final[$slug] = $results[$slug];
        }

        $data = ['day' => $day, 'results' => $final, 'next_opens_at' => $state['next_opens_at']];

        if ($counts['accepted'] + $counts['duplicate'] === 0) {
            throw new AwardsException('No votes were recorded.', $counts['locked'] > 0 ? 409 : 422, [], $data);
        }

        return Result::ok($data + ['accepted' => $counts['accepted']],
            $counts['accepted'] > 0 ? 'Your votes were recorded.' : 'Your votes were already recorded today.');
    }

    /** @return array{status: string, nominee: ?int, message: string} */
    private static function outcome(string $status, ?int $nominee, string $message): array {
        return ['status' => $status, 'nominee' => $nominee, 'message' => $message];
    }

    /** Why voting cannot be closed early right now, or null. Used before and under the lock. */
    private function closeEarlyProblem(array $edition, DateTimeImmutable $now): ?string {
        if ($edition['archived_at'] !== null || $edition['phase'] !== 'voting') {
            return 'Only voting that is running can be closed early.';
        }

        $window = $this->windows->forEdition((int) $edition['id'])['voting'] ?? null;

        if ($window === null) {
            return 'There is no voting period.';
        }

        $state = DailyWindow::state(
            DailyWindow::parse((string) $window['opens_at']),
            DailyWindow::parse((string) $window['closes_at']),
            empty($window['closed_early_at']) ? null : DailyWindow::parse((string) $window['closed_early_at']),
            $now
        );

        return match ($state['period']) {
            'scheduled' => 'Voting has not opened yet.',
            'closed' => 'Voting has already closed.',
            default => null,
        };
    }
}