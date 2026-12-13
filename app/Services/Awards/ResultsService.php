<?php
declare(strict_types=1);

namespace App\Services\Awards;

use App\Database\Database;
use App\Models\AnaaCategory;
use App\Models\AnaaEdition;
use App\Models\AnaaOfficialNominee;
use App\Models\AnaaPhaseWindow;
use App\Models\AnaaResults;
use App\Models\AnaaRunoff;
use App\Models\AnaaVote;
use App\Services\AuditService;
use DateTimeImmutable;

/**
 * Results are immutable revisions. Every calculation (the first one after voting closes, a runoff closing,
 * a ban invalidation) inserts a NEW revision with its own rows; earlier revisions are never updated, so
 * each stays as evidence. Winners are decided by votes only: Outcome decides, and no method here lets
 * anyone pick a winner. Confirmation (Stage 4c-2) only stamps the revision that was reviewed.
 *
 * Vote counts are private to administrators: nothing here is for members.
 */
final class ResultsService {
    private const ISO = 'Y-m-d\TH:i:s\Z';
    private const REASONS = ['initial', 'runoff_closed', 'runoff_voided', 'ban_invalidation'];

    private static ?self $instance = null;

    public function __construct(private AnaaEdition $editions, private AnaaPhaseWindow $windows,
        private AnaaCategory $categories, private AnaaOfficialNominee $official, private AnaaVote $votes,
        private AnaaRunoff $runoffs, private AnaaResults $results
    ) {}

    public static function make(): self {
        $db = Database::connection();

        return self::$instance ??= new self(new AnaaEdition($db), new AnaaPhaseWindow($db), new AnaaCategory($db),
            new AnaaOfficialNominee($db), new AnaaVote($db), new AnaaRunoff($db), new AnaaResults($db));
    }

    /** The newest result revision of an edition, or null before the first calculation. */
    public function latestRevision(int $editionId): ?array {
        return $this->results->latestRevision($editionId);
    }

    // =========================================================================
    // Calculating
    // =========================================================================
    /** The first calculation, once voting has closed. Idempotent: a second call returns the existing revision. */
    public function calculate(int $editionId, array $user, ?DateTimeImmutable $now = null): array {
        return Result::run(function () use ($editionId, $user, $now): array {
            self::assertAdmin($user);
            $now ??= DailyWindow::now();

            return Database::transaction(function () use ($editionId, $user, $now): array {
                $edition = $this->editions->find($editionId, true);

                if ($edition === null) {
                    throw new AwardsException('Edition not found.', 404);
                }

                EditionService::assertWritable($edition);

                if ($edition['phase'] !== 'voting') {
                    throw new AwardsException('Results can only be calculated while the edition is in Voting.', 409);
                }

                $window = $this->windows->forEdition($editionId)['voting'] ?? null;

                if ($window === null || !self::closed($window, $now)) {
                    throw new AwardsException('Voting is still open. Results are calculated once it closes.', 409);
                }

                $existing = $this->results->latestRevision($editionId);

                if ($existing !== null) {
                    return Result::ok(['already_calculated' => true, 'revision' => (int) $existing['revision']],
                        'The results were already calculated.');
                }

                $made = $this->computeRevision($edition, 'initial', (int) $user['id'], null, $now);
                AuditService::record('anaa.results.calculated', 'anaa_edition', (string) $editionId, 'success', [
                    'award_year' => (int) $edition['award_year'], 'revision' => $made['revision'], 'reason' => 'initial',
                    'categories' => $made['categories'], 'ties' => $made['ties'],
                ], AuditService::actorFrom($user));

                return Result::ok(['revision' => $made['revision'], 'ties' => $made['ties']], 'Results calculated.');
            });
        });
    }

    /**
     * After every runoff has closed (or after a ban during one), calculates a new revision that includes
     * the runoff stage. Idempotent: if the latest revision already settles every live runoff it does nothing.
     */
    public function calculateAfterRunoffs(int $editionId, array $user, ?DateTimeImmutable $now = null): array {
        return Result::run(function () use ($editionId, $user, $now): array {
            self::assertAdmin($user);
            $now ??= DailyWindow::now();

            return Database::transaction(function () use ($editionId, $user, $now): array {
                $edition = $this->editions->find($editionId, true);

                if ($edition === null) {
                    throw new AwardsException('Edition not found.', 404);
                }

                EditionService::assertWritable($edition);

                if ($edition['phase'] !== 'voting') {
                    throw new AwardsException('Results can only be calculated while the edition is in Voting.', 409);
                }

                $latest = $this->results->latestRevision($editionId);

                if ($latest === null) {
                    throw new AwardsException('Calculate the results first.', 409);
                }

                $runoffs = $this->runoffs->forEdition($editionId);

                if ($runoffs === []) {
                    throw new AwardsException('There are no runoffs.', 409);
                }

                foreach ($runoffs as $runoff) {
                    if (!self::closed($runoff, $now)) {
                        throw new AwardsException('A runoff is still open. Results are calculated once every runoff has closed.', 409);
                    }
                }

                $outcomes = [];

                foreach ($this->results->categories((int) $latest['id']) as $row) {
                    $outcomes[(int) $row['category_id']] = (string) $row['outcome'];
                }

                $stale = false;

                foreach ($runoffs as $categoryId => $runoff) {
                    if ($runoff['review_decision'] !== 'voided'
                        && !in_array($outcomes[$categoryId] ?? '', ['runoff_winner', 'runoff_tie'], true)
                    ) {
                        $stale = true;
                        break;
                    }
                }

                if (!$stale) {
                    return Result::ok(['already_calculated' => true, 'revision' => (int) $latest['revision']],
                        'The results already include the runoffs.');
                }

                $made = $this->computeRevision($edition, 'runoff_closed', (int) $user['id'], null, $now);
                AuditService::record('anaa.results.calculated', 'anaa_edition', (string) $editionId, 'success', [
                    'award_year' => (int) $edition['award_year'], 'revision' => $made['revision'], 'reason' => 'runoff_closed',
                    'categories' => $made['categories'], 'ties' => $made['ties'],
                ], AuditService::actorFrom($user));

                return Result::ok(['revision' => $made['revision'], 'ties' => $made['ties']], 'Results calculated.');
            });
        });
    }

    /**
     * Writes a new revision from the votes as they stand. CALL ONLY inside a transaction that holds the
     * edition row lock (FOR UPDATE): calculate(), the runoff closing and the ban invalidation all do.
     *
     * @return array{revision_id: int, revision: int, categories: int, ties: int}
     */
    public function computeRevision(array $edition, string $reason, ?int $userId, ?int $invalidationId,
        DateTimeImmutable $now
    ): array {
        if (!in_array($reason, self::REASONS, true)) {
            throw new \InvalidArgumentException('Unknown revision reason.');
        }

        $editionId = (int) $edition['id'];
        $previous = $this->results->latestRevision($editionId);
        $previousLeaders = [];
        $previousLeader = [];
        $previousFlag = [];
        $previousNote = [];

        if ($previous !== null) {
            foreach ($this->results->categories((int) $previous['id']) as $row) {
                $previousLeader[(int) $row['category_id']] = $row['leader_nominee_id'] === null ? null : (int) $row['leader_nominee_id'];
                $previousFlag[(int) $row['category_id']] = (int) $row['needs_review'] === 1;
                $previousNote[(int) $row['category_id']] = $row['review_note'];
            }

            foreach ($this->results->nominees((int) $previous['id']) as $row) {
                if ($row['stage'] === 'original' && (int) $row['rank_position'] === 1) {
                    $previousLeaders[(int) $row['category_id']][] = (int) $row['official_nominee_id'];
                }
            }
        }

        $nominees = [];

        foreach ($this->official->forEdition($editionId) as $row) {
            $nominees[(int) $row['category_id']][] = $row;
        }

        $tally = $this->votes->tally($editionId);
        $totals = $this->votes->categoryTotals($editionId);
        $runoffs = $this->runoffs->forEdition($editionId);
        $revisionNumber = $this->results->nextNumber($editionId);
        $revisionId = $this->results->createRevision($editionId, $revisionNumber, $reason, $invalidationId, $userId);
        $categoryCount = 0;
        $ties = 0;

        foreach ($this->categories->forEdition($editionId) as $category) {
            $categoryId = (int) $category['id'];
            $list = $nominees[$categoryId] ?? [];

            if ((int) $category['is_active'] !== 1 || $list === []) {
                continue;
            }

            $votes = [];
            $voters = [];

            foreach ($list as $nominee) {
                $id = (int) $nominee['id'];
                $votes[$id] = $tally[$id]['votes'] ?? 0;
                $voters[$id] = $tally[$id]['voters'] ?? 0;
            }

            $leaders = Outcome::leaders($votes);
            $sortedLeaders = $leaders;
            sort($sortedLeaders);
            $runoff = $runoffs[$categoryId] ?? null;
            $voided = $runoff !== null && $runoff['review_decision'] === 'voided';
            $runoffInfo = null;
            $runoffVotes = [];
            $runoffVoters = [];

            if ($runoff !== null) {
                foreach ($this->runoffs->tally((int) $runoff['id']) as $nomineeId => $counts) {
                    $runoffVotes[$nomineeId] = $counts['votes'];
                    $runoffVoters[$nomineeId] = $counts['voters'];
                }

                $runoffInfo = [
                    'closed' => self::closed($runoff, $now),
                    'leaders' => Outcome::leaders($runoffVotes),
                    'voided' => $voided,
                ];
            }

            $decision = Outcome::decide($leaders, $runoffInfo);
            $flag = false;
            $note = null;

            if ($previous !== null) {
                $before = $previousLeaders[$categoryId] ?? [];
                sort($before);

                if ($before !== $sortedLeaders) {
                    $flag = true;
                    $note = "The tie or leader changed since revision {$previous['revision']}.";
                } elseif (($previousLeader[$categoryId] ?? null) !== null && $decision['leader'] !== null
                    && $previousLeader[$categoryId] !== $decision['leader']
                ) {
                    $flag = true;
                    $note = "The winner changed since revision {$previous['revision']}.";
                }
            }

            // A flag nobody has acknowledged survives a recalculation. Acknowledgement happens only when a
            // revision is confirmed, so a flag on an unconfirmed revision carries forward.
            if ($previous !== null && $previous['confirmed_at'] === null && ($previousFlag[$categoryId] ?? false)) {
                $flag = true;
                $note ??= $previousNote[$categoryId] ?? 'Flagged in an earlier revision.';
            }

            if ($runoff !== null && !$voided && ((int) $runoff['needs_review'] === 1 || $reason === 'ban_invalidation')) {
                $flag = true;
                $note = 'The runoff needs review.';
            }

            $this->results->insertCategory([
                'revision_id' => $revisionId, 'category_id' => $categoryId,
                'total_votes' => array_sum($votes), 'distinct_voters' => $totals[$categoryId]['voters'] ?? 0,
                'outcome' => $decision['outcome'], 'leader_nominee_id' => $decision['leader'],
                'needs_review' => $flag, 'review_note' => $note,
            ]);
            $this->insertStage($revisionId, $categoryId, 'original', null, $votes, $voters);

            if ($runoff !== null) {
                $this->insertStage($revisionId, $categoryId, 'runoff', (int) $runoff['id'], $runoffVotes, $runoffVoters);
            }

            $categoryCount++;
            in_array($decision['outcome'], ['tie', 'runoff_tie'], true) && $ties++;
        }

        return ['revision_id' => $revisionId, 'revision' => $revisionNumber, 'categories' => $categoryCount, 'ties' => $ties];
    }

    // =========================================================================
    // Reading (administrators only)
    // =========================================================================
    public function view(int $editionId): array {
        $edition = $this->editions->find($editionId);

        if ($edition === null) {
            return Result::fail('Edition not found.', 404);
        }

        $revisions = array_map(fn (array $row): array => [
            'revision' => (int) $row['revision'],
            'reason' => (string) $row['reason'],
            'created_at' => self::iso((string) $row['created_at']),
            'confirmed_at' => self::iso($row['confirmed_at']),
        ], $this->results->revisions($editionId));
        $latest = $this->results->latestRevision($editionId);
        $current = null;

        if ($latest !== null) {
            $titles = [];

            foreach ($this->official->forEdition($editionId) as $row) {
                $titles[(int) $row['id']] = (string) $row['title'];
            }

            $stages = [];

            foreach ($this->results->nominees((int) $latest['id']) as $row) {
                $stages[(int) $row['category_id']][(string) $row['stage']][] = [
                    'id' => (int) $row['official_nominee_id'],
                    'title' => $titles[(int) $row['official_nominee_id']] ?? '',
                    'votes' => (int) $row['votes'],
                    'distinct_voters' => (int) $row['distinct_voters'],
                    'rank' => (int) $row['rank_position'],
                    'percent' => (float) $row['percent'],
                    'margin' => $row['margin'] === null ? null : (int) $row['margin'],
                ];
            }

            $names = [];

            foreach ($this->categories->forEdition($editionId) as $category) {
                $names[(int) $category['id']] = ['id' => (int) $category['id'], 'slug' => (string) $category['slug'], 'name' => (string) $category['name']];
            }

            $categories = [];

            foreach ($this->results->categories((int) $latest['id']) as $row) {
                $categoryId = (int) $row['category_id'];
                $categories[] = [
                    'category' => $names[$categoryId] ?? ['id' => $categoryId, 'slug' => '', 'name' => ''],
                    'total_votes' => (int) $row['total_votes'],
                    'distinct_voters' => (int) $row['distinct_voters'],
                    'outcome' => (string) $row['outcome'],
                    'leader' => $row['leader_nominee_id'] === null ? null : (int) $row['leader_nominee_id'],
                    'needs_review' => (bool) $row['needs_review'],
                    'review_note' => $row['review_note'],
                    'nominees' => $stages[$categoryId]['original'] ?? [],
                    'runoff' => $stages[$categoryId]['runoff'] ?? null,
                ];
            }

            $current = [
                'revision' => (int) $latest['revision'],
                'reason' => (string) $latest['reason'],
                'confirmed' => $latest['confirmed_at'] !== null,
                'confirmed_at' => self::iso($latest['confirmed_at']),
                'categories' => $categories,
            ];
        }

        return Result::ok(['phase' => (string) $edition['phase'], 'revisions' => $revisions, 'current' => $current]);
    }

    // =========================================================================
    // Internals
    // =========================================================================
    /** Only administrators calculate results. Moderators keep every other Awards action. */
    private static function assertAdmin(array $user): void {
        Guard::staff($user);

        if ((string) ($user['role'] ?? '') !== 'admin') {
            throw new AwardsException('Only administrators can calculate results.', 403);
        }
    }
    
    /**
     * @param array<int, int> $votes nominee id => votes
     * @param array<int, int> $voters nominee id => distinct voters
     */
    private function insertStage(int $revisionId, int $categoryId, string $stage, ?int $runoffId, array $votes, array $voters): void {
        $ranked = Ranking::rank($votes, PHP_INT_MAX);
        $total = array_sum($votes);
        $sorted = array_values($votes);
        rsort($sorted);
        $leaderMargin = ($sorted[0] ?? 0) - ($sorted[1] ?? 0); // 0 when tied for first

        foreach ($votes as $nomineeId => $count) {
            $rank = $ranked[$nomineeId]['rank'];
            $this->results->insertNominee([
                'revision_id' => $revisionId, 'category_id' => $categoryId, 'stage' => $stage, 'runoff_id' => $runoffId,
                'official_nominee_id' => $nomineeId, 'votes' => $count, 'distinct_voters' => $voters[$nomineeId] ?? 0,
                'rank_position' => $rank, 'percent' => $total > 0 ? round($count / $total * 100, 2) : 0,
                'margin' => $rank === 1 ? $leaderMargin : null,
            ]);
        }
    }

    /** @param array<string, mixed> $window a phase window or runoff row (opens_at, closes_at, closed_early_at) */
    private static function closed(array $window, DateTimeImmutable $now): bool {
        return DailyWindow::state(
            DailyWindow::parse((string) $window['opens_at']),
            DailyWindow::parse((string) $window['closes_at']),
            empty($window['closed_early_at']) ? null : DailyWindow::parse((string) $window['closed_early_at']),
            $now
        )['period'] === 'closed';
    }

    private static function iso(?string $dateTime): ?string {
        return $dateTime === null || $dateTime === '' ? null : DailyWindow::parse($dateTime)->format(self::ISO);
    }
}