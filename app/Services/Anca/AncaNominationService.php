<?php
declare(strict_types=1);

namespace App\Services\Anca;

use App\Database\Database;
use App\Models\AncaCategory;
use App\Models\AncaEdition;
use App\Models\AncaMember;
use App\Models\AncaNomination;
use App\Services\Awards\AwardsException;
use App\Services\Awards\DailyWindow;
use App\Services\Awards\Input;
use App\Services\Awards\Participation;
use App\Services\Awards\Result;
use App\Support\Avatar;
use DateTimeImmutable;

/** Member nominations. $now is injectable only so the clock can be tested. */
final class AncaNominationService {
    public const REASON_MAX = 160;
    private const SEARCH_MIN = 2;
    private const SEARCH_MAX = 50;

    private static ?self $instance = null;

    public function __construct(private AncaEdition $editions, private AncaCategory $categories,
        private AncaMember $members, private AncaNomination $nominations
    ) {}

    public static function make(): self {
        $db = Database::connection();

        return self::$instance ??= new self(new AncaEdition($db), new AncaCategory($db), new AncaMember($db),
            new AncaNomination($db));
    }

    public function suggestions(array $user, mixed $categorySlug, ?DateTimeImmutable $now = null): array {
        return Result::run(function () use ($user, $categorySlug, $now): array {
            $now ??= DailyWindow::now();
            Participation::assertMember($user, $now);
            $edition = $this->openEdition($now);
            $category = $this->category((int) $edition['id'], $categorySlug);
            $seed = "anca:{$edition['id']}:{$category['id']}:{$user['id']}:";
            $rows = $this->members->suggested((string) $category['eligibility'], (int) $user['id'], self::stamp($now), $seed);

            return Result::ok(['items' => array_map([self::class, 'member'], $rows)]);
        });
    }

    public function search(array $user, mixed $categorySlug, mixed $query, ?DateTimeImmutable $now = null): array {
        return Result::run(function () use ($user, $categorySlug, $query, $now): array {
            $now ??= DailyWindow::now();
            Participation::assertMember($user, $now);
            $text = is_string($query) ? Input::clean($query) : '';
            $text = ltrim($text, '@');

            if (mb_strlen($text) < self::SEARCH_MIN || mb_strlen($text) > self::SEARCH_MAX) {
                throw new AwardsException('Type at least 2 characters to search.', 422);
            }

            $edition = $this->openEdition($now);
            $category = $this->category((int) $edition['id'], $categorySlug);
            $rows = $this->members->search((string) $category['eligibility'], (int) $user['id'], self::stamp($now), $text);

            return Result::ok(['items' => array_map([self::class, 'member'], $rows)]);
        });
    }

    /** A nomination is permanent. Replaying the same one succeeds without recording anything new. */
    public function submit(array $user, mixed $categorySlug, mixed $nomineeId, mixed $reason = null,
        ?DateTimeImmutable $now = null
    ): array {
        return Result::run(function () use ($user, $categorySlug, $nomineeId, $reason, $now): array {
            $now ??= DailyWindow::now();
            Participation::assertMember($user, $now);
            $userId = (int) $user['id'];
            $targetId = Input::intIn($nomineeId, 1, 999999999);

            if ($targetId === null) {
                throw new AwardsException('Choose a member to nominate.', 422);
            }

            if ($targetId === $userId) {
                throw new AwardsException('You cannot nominate yourself.', 422);
            }

            $text = $this->reason($reason);

            return self::transaction(function () use ($userId, $targetId, $text, $categorySlug, $now): array {
                $edition = $this->openEdition($now, true);
                $category = $this->category((int) $edition['id'], $categorySlug);
                $categoryId = (int) $category['id'];
                $existing = $this->nominations->findFor($categoryId, $userId);

                if ($existing !== null) {
                    return $this->repeated($existing, $targetId, (string) $category['slug']);
                }

                if ($this->members->findEligible($targetId, (string) $category['eligibility'], $userId,
                    self::stamp($now)) === null
                ) {
                    throw new AwardsException('That member cannot be nominated in this category.', 422);
                }

                try {
                    $this->nominations->insert((int) $edition['id'], $categoryId, $userId, $targetId, $text);
                } catch (\PDOException $e) {
                    if ((int) ($e->errorInfo[1] ?? 0) !== 1062) {
                        throw $e;
                    }

                    $existing = $this->nominations->findFor($categoryId, $userId, true);

                    if ($existing === null) {
                        throw $e;
                    }

                    return $this->repeated($existing, $targetId, (string) $category['slug']);
                }

                return Result::ok(['category' => (string) $category['slug'], 'nominee' => $targetId,
                    'already_submitted' => false], 'Nomination submitted.');
            });
        });
    }

    /** What the member page needs. Only this member's own choices, never counts. */
    public function status(array $user, ?DateTimeImmutable $now = null): array {
        $now ??= DailyWindow::now();
        $edition = $this->editions->active();

        if ($edition === null) {
            return Result::ok(['edition' => null, 'period' => null, 'categories' => []]);
        }

        $editionId = (int) $edition['id'];
        $period = $this->editions->periods($editionId)['nominations'] ?? null;
        $mine = [];

        foreach ($this->nominations->forNominator($editionId, (int) $user['id']) as $row) {
            $mine[(int) $row['category_id']] = $row;
        }

        $categories = [];

        foreach ($this->categories->forEdition($editionId) as $category) {
            if ((int) $category['is_active'] !== 1) {
                continue;
            }

            $own = $mine[(int) $category['id']] ?? null;
            $categories[] = [
                'slug' => (string) $category['slug'],
                'name' => (string) $category['name'],
                'description' => (string) $category['description'],
                'prompt' => $category['prompt'],
                'accent' => (string) $category['accent'],
                'eligibility' => (string) $category['eligibility'],
                'nomination' => $own === null ? null : [
                    'nominee' => $own['id'] === null ? null : self::member($own),
                    'reason' => $own['reason'],
                ],
            ];
        }

        return Result::ok([
            'edition' => ['id' => $editionId, 'year' => (int) $edition['award_year'], 'phase' => (string) $edition['phase']],
            'period' => $period === null ? null : AncaEditionService::presentPeriod($period, $now),
            'categories' => $categories,
        ]);
    }

    // ---- Internals --------------------------------------------------------------------------------
    private function openEdition(DateTimeImmutable $now, bool $lock = false): array {
        // A shared lock: an admin transition (FOR UPDATE) waits for submissions in flight.
        $edition = $lock ? $this->editions->activeShared() : $this->editions->active();
        $period = $edition === null ? null : ($this->editions->periods((int) $edition['id'])['nominations'] ?? null);

        if ($edition === null || $edition['phase'] !== 'nominations' || $period === null) {
            throw new AwardsException('Nominations are not open.', 409);
        }

        $state = AncaWindow::state($period, $now);

        if (!$state['accepting']) {
            throw new AwardsException($state['period'] === 'scheduled'
                ? 'Nominations have not opened yet.' : 'Nominations have closed.', 409);
        }

        return $edition;
    }

    private function category(int $editionId, mixed $slug): array {
        $category = is_string($slug) ? $this->categories->findBySlug($editionId, strtolower(trim($slug))) : null;

        if ($category === null || (int) $category['is_active'] !== 1) {
            throw new AwardsException('That category is not available.', 404);
        }

        return $category;
    }

    private function reason(mixed $reason): ?string {
        if ($reason !== null && !is_string($reason)) {
            throw new AwardsException('Please fix the highlighted fields.', 422, ['reason' => 'The reason must be text.']);
        }

        $text = $reason === null ? '' : Input::clean($reason, true);

        if (mb_strlen($text) > self::REASON_MAX) {
            throw new AwardsException('Please fix the highlighted fields.', 422,
                ['reason' => 'The reason must be ' . self::REASON_MAX . ' characters or fewer.']);
        }

        return $text === '' ? null : $text;
    }

    private function repeated(array $existing, int $targetId, string $slug): array {
        if ($existing['nominee_id'] === null || (int) $existing['nominee_id'] !== $targetId) {
            throw new AwardsException('You have already nominated in this category. Nominations are permanent.', 409);
        }

        return Result::ok(['category' => $slug, 'nominee' => $targetId, 'already_submitted' => true],
            'You have already made this nomination.');
    }

    private static function member(array $row): array {
        $username = (string) $row['username'];

        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['fullname'],
            'username' => $username,
            'avatar' => (string) ($row['avatar'] ?? '') !== '' ? (string) $row['avatar'] : null,
            'color' => Avatar::color($username !== '' ? $username : (string) $row['fullname']),
        ];
    }

    private static function stamp(DateTimeImmutable $now): string {
        return $now->format(DailyWindow::DATETIME_FORMAT);
    }

    /** Retries a deadlock or lock timeout, unless an outer transaction owns the work. */
    private static function transaction(callable $work): array {
        $pdo = Database::connection();

        for ($attempt = 1; ; $attempt++) {
            try {
                return Database::transaction($work);
            } catch (\PDOException $e) {
                if ($attempt >= 3 || $pdo->inTransaction()
                    || !in_array((int) ($e->errorInfo[1] ?? 0), [1205, 1213], true)
                ) {
                    throw $e;
                }

                usleep(50000 * $attempt);
            }
        }
    }
}