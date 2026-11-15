<?php
declare(strict_types=1);

namespace App\Services\Awards;

use App\Core\Logger;
use App\Database\Database;
use App\Models\AnaaEdition;
use App\Models\AnaaRunoff;
use App\Models\AnaaVote;
use App\Models\AnaaVoteInvalidation;
use App\Services\AuditService;
use DateTimeImmutable;

/**
 * When a member is banned while an edition is running (phase voting), their votes (original and runoff) for
 * that edition are removed and the results are recalculated as a NEW revision. Guarantees:
 *  - a completed edition (winners, archived) and a pre-voting edition are never touched
 *  - transactional and idempotent: the ledger row is claimed first under a unique key, so the same ban is
 *    processed once, and the audit row is written in the same transaction
 *  - the previous revision stays as evidence; the new one is unconfirmed
 *  - a runoff is never cancelled: it is flagged for explicit review
 *  - nominations are not affected (a separate requirement)
 * Taking the edition's FOR UPDATE lock also waits for votes in flight, so no vote slips past a ban.
 */
final class VoteIntegrityService {
    private const SWEEP_BATCH = 50;

    private static ?self $instance = null;

    public function __construct(private AnaaEdition $editions, private AnaaVote $votes, private AnaaRunoff $runoffs,
        private AnaaVoteInvalidation $ledger, private ResultsService $results
    ) {}

    public static function make(): self {
        $db = Database::connection();

        return self::$instance ??= new self(new AnaaEdition($db), new AnaaVote($db), new AnaaRunoff($db),
            new AnaaVoteInvalidation($db), ResultsService::make());
    }

    /**
     * $actor is an AuditService::actorFrom() snapshot, or null when the system (the sweep) triggers it.
     * Returns status 'invalidated', or 'ignored' with a reason: not_banned, no_active_edition, not_running,
     * no_votes or already_processed.
     */
    public function invalidateForBannedMember(int $userId, ?array $actor = null, ?DateTimeImmutable $now = null): array {
        return Result::run(function () use ($userId, $actor, $now): array {
            $now ??= DailyWindow::now();

            return Database::transaction(function () use ($userId, $actor, $now): array {
                $standing = $this->votes->memberStanding($userId);

                if ($standing === null || $standing['banned_at'] === null) {
                    return self::ignored('not_banned');
                }

                $active = $this->editions->active();
                $edition = $active === null ? null : $this->editions->find((int) $active['id'], true);

                if ($active === null || $edition === null) {
                    return self::ignored('no_active_edition');
                }

                // Under the lock, so a vote cannot be recorded while this runs. Only a running edition changes.
                if ($edition['phase'] !== 'voting') {
                    return self::ignored('not_running');
                }

                $editionId = (int) $edition['id'];

                if ($this->votes->countForUser($editionId, $userId) + $this->runoffs->countVotesForUser($editionId, $userId) === 0) {
                    return self::ignored('no_votes');
                }

                $invalidationId = $this->ledger->claim($editionId, $userId, (string) $standing['banned_at']);

                if ($invalidationId === null) {
                    return self::ignored('already_processed');
                }

                $removed = $this->votes->deleteForUser($editionId, $userId);
                $runoffRemoved = $this->runoffs->deleteVotesForUser($editionId, $userId);
                $voteCount = array_sum($removed);
                $runoffCount = array_sum($runoffRemoved);
                $this->ledger->finish($invalidationId, $voteCount, $runoffCount,
                    json_encode(['categories' => $removed, 'runoffs' => $runoffRemoved], JSON_THROW_ON_ERROR));

                // A runoff is never cancelled. It is flagged so an administrator must keep or void it explicitly.
                foreach ($this->runoffs->forEdition($editionId) as $categoryId => $runoff) {
                    if ($runoff['review_decision'] !== 'voided'
                        && (isset($removed[$categoryId]) || isset($runoffRemoved[(int) $runoff['id']]))
                    ) {
                        $this->runoffs->markNeedsReview((int) $runoff['id'], "A banned member's votes were removed.");
                    }
                }

                $revision = null;

                if ($this->results->latestRevision($editionId) !== null) {
                    $made = $this->results->computeRevision($edition, 'ban_invalidation', null, $invalidationId, $now);
                    $revision = $made['revision'];
                }

                AuditService::record('anaa.votes.invalidated', 'anaa_edition', (string) $editionId, 'success', [
                    'award_year' => (int) $edition['award_year'], 'user_id' => $userId, 'votes' => $voteCount,
                    'runoff_votes' => $runoffCount, 'categories' => count($removed) + count($runoffRemoved), 'revision' => $revision,
                ], $actor);

                return Result::ok(['status' => 'invalidated', 'votes' => $voteCount, 'runoff_votes' => $runoffCount,
                    'revision' => $revision], 'The banned member\'s votes were removed.');
            });
        });
    }

    /**
     * Finds banned members who still have votes in a running edition (a ban made through any path) and
     * invalidates them. Safe to run repeatedly: processed members no longer have votes. Meant for the
     * awards worker (Stage 7).
     *
     * @return array{processed: int, failed: int}
     */
    public function sweep(?DateTimeImmutable $now = null): array {
        $processed = 0;
        $failed = 0;

        foreach ($this->ledger->candidates(self::SWEEP_BATCH) as $userId) {
            try {
                $result = $this->invalidateForBannedMember($userId, null, $now);
                ($result['success'] ?? false) && ($result['status'] ?? '') === 'invalidated' ? $processed++ : $failed += ($result['success'] ?? false) ? 0 : 1;
            } catch (\Throwable $e) {
                Logger::error($e);
                $failed++;
            }
        }

        return ['processed' => $processed, 'failed' => $failed];
    }

    /** @return array<string, mixed> */
    private static function ignored(string $reason): array {
        return Result::ok(['status' => 'ignored', 'reason' => $reason]);
    }
}