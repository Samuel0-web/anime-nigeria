<?php
declare(strict_types=1);

namespace App\Services\Awards;

use App\Database\Database;
use App\Models\AnaaCategory;
use App\Models\AnaaEdition;
use App\Models\AnaaNomination;
use App\Models\AnaaPhaseWindow;
use App\Models\AnaaPotentialNominee;
use DateTimeImmutable;

/**
 * Member nominations. Every rule is enforced here and in the database, never in the browser:
 * authenticated and allowed to take part, active edition in Nominations with the period accepting
 * right now (UTC, 06:00 to 00:00), a published shortlist, a candidate that really belongs to the
 * chosen category, and one nomination per category per UTC day (UNIQUE key).
 *
 * $now is injectable only so the clock can be tested; callers outside tests omit it.
 */
final class NominationService {
    private static ?self $instance = null;

    public function __construct(private AnaaEdition $editions, private AnaaPhaseWindow $windows,
        private AnaaCategory $categories, private AnaaPotentialNominee $nominees, private AnaaNomination $nominations
    ) {}

    public static function make(): self {
        $db = Database::connection();

        return self::$instance ??= new self(new AnaaEdition($db), new AnaaPhaseWindow($db), new AnaaCategory($db),
            new AnaaPotentialNominee($db), new AnaaNomination($db));
    }

    /** @param array<string, mixed> $user the authenticated member's users row */
    public function submit(array $user, mixed $categorySlug, mixed $nomineeId, ?DateTimeImmutable $now = null): array {
        return Result::run(function () use ($user, $categorySlug, $nomineeId, $now): array {
            $now ??= DailyWindow::now();
            Participation::assertMember($user, $now);
            $slug = is_string($categorySlug) ? strtolower(trim($categorySlug)) : '';
            $candidateId = Input::intIn($nomineeId, 1, 999999999);

            if ($slug === '' || $candidateId === null) {
                throw new AwardsException('Choose a category and a candidate.', 422);
            }

            return Database::transaction(function () use ($user, $slug, $candidateId, $now): array {
                // A shared lock on the edition row: an admin transition (FOR UPDATE) waits for us.
                $edition = $this->editions->activeShared();

                if ($edition === null) {
                    throw new AwardsException('Nominations are not open.', 409);
                }

                $editionId = (int) $edition['id'];
                $state = Participation::assertOpen($edition, $this->windows->forEdition($editionId)['nominations'] ?? null,
                    'nominations', $now);

                if ($edition['shortlist_published_at'] === null) {
                    throw new AwardsException('Nominations are not open.', 409);
                }

                $category = $this->categories->findBySlug($editionId, $slug);

                if ($category === null || (int) $category['is_active'] !== 1) {
                    throw new AwardsException('That category is not available.', 404);
                }

                // Looked up inside the chosen category, so an id from another category (or edition) is refused.
                if ($this->nominees->findInCategory((int) $category['id'], $candidateId) === null) {
                    throw new AwardsException("That candidate is not on this category's shortlist.", 422);
                }

                $day = DailyWindow::dayOf($now);
                $userId = (int) $user['id'];
                $already = false;

                try {
                    $this->nominations->insert($editionId, (int) $category['id'], $candidateId, $userId, $day);
                } catch (\PDOException $e) {
                    if ((int) ($e->errorInfo[1] ?? 0) !== 1062) {
                        throw $e;
                    }

                    $existing = $this->nominations->findDay($editionId, (int) $category['id'], $userId, $day);

                    if ($existing === null || (int) $existing['potential_nominee_id'] !== $candidateId) {
                        throw new AwardsException('You have already nominated in this category today.', 409, [], [
                            'next_opens_at' => $state['next_opens_at'],
                            'nominated' => $existing === null ? null : (int) $existing['potential_nominee_id'],
                        ]);
                    }

                    $already = true; // the same request replayed: success, nothing new recorded
                }

                return Result::ok([
                    'category' => $slug,
                    'nominee' => $candidateId,
                    'day' => $day,
                    'already_submitted' => $already,
                    'next_opens_at' => $state['next_opens_at'],
                ], $already ? 'You have already made this nomination today.' : 'Nomination submitted.');
            });
        });
    }

    /** What the member page needs: the window and which categories are locked for this member today. */
    public function status(array $user, ?DateTimeImmutable $now = null): array {
        $now ??= DailyWindow::now();
        $day = DailyWindow::dayOf($now);
        $edition = $this->editions->active();

        if ($edition === null) {
            return Result::ok(['edition' => null, 'window' => null, 'day' => $day, 'submitted_today' => []]);
        }

        $editionId = (int) $edition['id'];
        $phase = (string) $edition['phase'];
        $windows = $this->windows->forEdition($editionId);
        $derived = PhaseStatus::derive($phase, in_array($phase, ['nominations', 'voting'], true) ? ($windows[$phase] ?? null) : null, $now);
        $slugs = [];

        foreach ($this->categories->forEdition($editionId) as $category) {
            $slugs[(int) $category['id']] = (string) $category['slug'];
        }

        $submitted = [];

        foreach ($this->nominations->forUserDay($editionId, (int) $user['id'], $day) as $row) {
            $slug = $slugs[(int) $row['category_id']] ?? null;
            $slug === null || $submitted[$slug] = (int) $row['potential_nominee_id'];
        }

        return Result::ok([
            'edition' => ['id' => $editionId, 'year' => (int) $edition['award_year'], 'phase' => $phase, 'status' => $derived['status']],
            'window' => $derived['window'],
            'day' => $day,
            'submitted_today' => $submitted,
        ]);
    }
}