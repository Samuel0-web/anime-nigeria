<?php
declare(strict_types=1);

namespace App\Services\Awards;

use App\Core\Logger;
use App\Database\Database;
use App\Models\AnaaCategory;
use App\Models\AnaaEdition;
use App\Models\AnaaEditionSnapshot;
use App\Models\AnaaOfficialNominee;
use App\Models\AnaaPhaseTransition;
use App\Models\AnaaResults;
use App\Models\AnaaRunoff;
use App\Models\AnaaWinner;
use App\Services\AuditService;
use DateTimeImmutable;

/**
 * Winners to archived. Administrators only, protected by step-up, and irreversible. In one transaction under the
 * edition lock it copies the artwork, makes sure the winners campaign is in the ledger, writes the one frozen
 * snapshot, records the transition and archives the edition (which also stops it being active). If any image
 * cannot be copied, nothing is archived.
 *
 * Call settle() after the protected change has finished, successful or not: it removes the image copies of an
 * attempt that rolled back.
 *
 * $now is injectable only so the clock can be tested; callers outside tests omit it.
 */
final class ArchiveService {
    private static ?self $instance = null;

    public function __construct(private AnaaEdition $editions, private AnaaCategory $categories,
        private AnaaOfficialNominee $official, private AnaaResults $results, private AnaaRunoff $runoffs,
        private AnaaWinner $winners, private AnaaPhaseTransition $transitions, private AnaaEditionSnapshot $snapshots,
        private CommsService $comms, private ArchiveImages $images
    ) {}

    public static function make(): self {
        $db = Database::connection();

        return self::$instance ??= new self(new AnaaEdition($db), new AnaaCategory($db), new AnaaOfficialNominee($db),
            new AnaaResults($db), new AnaaRunoff($db), new AnaaWinner($db), new AnaaPhaseTransition($db),
            new AnaaEditionSnapshot($db), CommsService::make(), ArchiveImages::make());
    }

    /** What the Results tab shows. Reads only. */
    public function readiness(int $editionId, array $user): array {
        return Result::run(function () use ($editionId, $user): array {
            Guard::staff($user);
            $edition = $this->editions->find($editionId);

            if ($edition === null) {
                throw new AwardsException('Edition not found.', 404);
            }

            $archived = $edition['phase'] === 'archived';
            $check = $archived ? null : $this->check($edition);
            $published = $edition['phase'] === 'winners' && !empty($edition['winners_published_at']);

            return Result::ok([
                'phase' => (string) $edition['phase'],
                'archived' => $archived,
                'can_manage' => self::isAdmin($user),
                'can_archive' => !$archived && self::isAdmin($user) && $check['errors'] === [],
                'problems' => $archived ? [] : array_values($check['errors']),
                'images' => $archived ? 0 : count($check['images']),
                'campaign' => $published ? $this->comms->winnersCampaignState($editionId) : null,
                'snapshot' => $archived ? ArchiveReader::make()->verify($editionId) : null,
            ]);
        });
    }

    public function prepare(int $editionId, array $user): array {
        $fail = static fn (array $errors, string $reason): array => ['errors' => $errors, 'reason' => $reason];

        try {
            self::assertAdmin($user);
        } catch (AwardsException $e) {
            return $fail(['permission' => $e->getMessage()], 'forbidden');
        }

        $edition = $this->editions->find($editionId);

        if ($edition === null) {
            return $fail(['edition' => 'Edition not found.'], 'validation');
        }

        $check = $this->check($edition);

        return $check['errors'] !== []
            ? $fail($check['errors'], 'precondition')
            : ['context' => ['edition_id' => $editionId]];
    }

    /** @return array{summary: list<string>, metadata: array<string, mixed>} */
    public function commit(array $context, array $user, ?DateTimeImmutable $now = null): array {
        $now ??= DailyWindow::now();

        return Database::transaction(function () use ($context, $user, $now): array {
            self::assertAdmin($user);
            $editionId = (int) $context['edition_id'];
            $edition = $this->editions->find($editionId, true);

            if ($edition === null) {
                throw new AwardsException('Edition not found.', 404);
            }

            $check = $this->check($edition);

            if ($check['errors'] !== []) {
                throw new AwardsException('The edition cannot be archived yet.', 409, $check['errors']);
            }

            // Files first: if one fails, the database has not been touched.
            $this->images->removeStaleTemps();
            $copies = [];

            foreach ($check['images'] as $source) {
                $copies[$source] = $this->images->copy($source);
            }

            $campaign = $this->comms->ensureWinnersCampaign($edition, $now);
            $at = $now->format(DailyWindow::DATETIME_FORMAT);
            $payload = ArchiveSnapshot::build($edition, $check['categories'], $copies, $at);
            $checksum = hash('sha256', $payload);
            $actor = AuditService::actorFrom($user);
            $nominees = array_sum(array_map(static fn (array $c): int => count($c['nominees']), $check['categories']));

            try {
                $this->snapshots->insert($editionId, ArchiveReader::KIND, $payload, $checksum, (int) $user['id']);
                $this->transitions->record($editionId, 'winners', 'archived', (int) $user['id'], $actor['label'],
                    json_encode(['checksum' => $checksum, 'campaign' => $campaign], JSON_THROW_ON_ERROR));
            } catch (\PDOException $e) {
                throw (int) ($e->errorInfo[1] ?? 0) === 1062
                    ? new AwardsException('This edition is already archived.', 409) : $e;
            }

            $this->editions->archive($editionId, $at);

            return [
                'summary' => ['Archived the ' . (int) $edition['award_year'] . ' edition.'],
                'metadata' => ['award_year' => (int) $edition['award_year'], 'categories' => count($check['categories']),
                    'nominees' => $nominees, 'images' => count(array_unique($copies)), 'checksum' => $checksum,
                    'campaign' => $campaign, 'reason' => null],
            ];
        });
    }

    /**
     * Removes image copies that no committed snapshot uses. It takes the edition lock first, so it cannot delete a
     * file that another attempt on this edition is in the middle of reusing. Does nothing inside a transaction.
     */
    public function settle(int $editionId): void {
        if (Database::connection()->inTransaction()) {
            return;
        }

        try {
            Database::transaction(function () use ($editionId): void {
                $this->editions->find($editionId, true);
                $this->images->discardUnreferenced(fn (string $hash): bool => $this->snapshots->mentions($hash));
            });
        } catch (\Throwable $e) {
            Logger::error($e); // keeping an unused copy is harmless: a retry reuses it
        }
    }

    // =========================================================================
    // Internals
    // =========================================================================
    /**
     * @param array<string, mixed> $edition
     * @return array{errors: array<string, string>, categories: list<array<string, mixed>>, images: list<string>}
     */
    private function check(array $edition): array {
        $errors = [];

        if ($edition['archived_at'] !== null || $edition['phase'] === 'archived') {
            $errors['edition'] = 'This edition is already archived.';
        } elseif ($edition['phase'] !== 'winners' || $edition['winners_published_at'] === null) {
            $errors['edition'] = 'Only an edition with published winners can be archived.';
        } elseif ($this->snapshots->integrity((int) $edition['id'], ArchiveReader::KIND) !== null) {
            $errors['edition'] = 'This edition already has a snapshot.';
        }

        [$categories, $problems] = $this->material($edition);
        $errors += $problems;
        $uses = [];
        $use = static function (?string $path, string $label) use (&$uses): void {
            $path !== null && $path !== '' && $uses[$path][] = $label;
        };
        $use($edition['hero_image'], 'Edition hero image');

        foreach ($categories as $category) {
            $use($category['image'], "{$category['name']}: category image");

            foreach ($category['nominees'] as $nominee) {
                $use($nominee['image'], "{$category['name']}: {$nominee['title']}");
            }
        }

        $number = 0;

        foreach ($uses as $path => $labels) {
            $problem = $this->images->problem((string) $path);

            if ($problem !== null) {
                $errors['image_' . ++$number] = implode(', ', array_unique($labels)) . ": {$problem} ({$path})";
            }
        }

        if ($uses !== [] && ($problem = $this->images->directoryProblem()) !== null) {
            $errors['folder'] = $problem;
        }

        return ['errors' => $errors, 'categories' => $categories, 'images' => array_map('strval', array_keys($uses))];
    }

    /**
     * Every category with official nominees. Once winners exist, each carries its winner (with the names frozen at
     * publication) and the votes of the revision the winners were published from, used for ordering only.
     *
     * @param array<string, mixed> $edition
     * @return array{0: list<array<string, mixed>>, 1: array<string, string>}
     */
    private function material(array $edition): array {
        $editionId = (int) $edition['id'];
        $nominees = [];

        foreach ($this->official->forEdition($editionId) as $row) {
            $nominees[(int) $row['category_id']][(int) $row['id']] = [
                'title' => (string) $row['title'], 'parent_title' => $row['parent_title'], 'image' => $row['image'],
            ];
        }

        $winners = [];

        foreach ($this->winners->forEdition($editionId) as $row) {
            $winners[(int) $row['category_id']] = $row;
        }

        $votes = [];

        if ($winners !== []) {
            foreach ($this->results->nominees((int) reset($winners)['revision_id']) as $row) {
                $votes[(int) $row['category_id']][(string) $row['stage']][(int) $row['official_nominee_id']] = (int) $row['votes'];
            }
        }

        $runoffs = $this->runoffs->forEdition($editionId);
        $out = [];
        $errors = [];

        foreach ($this->categories->forEdition($editionId) as $category) {
            $id = (int) $category['id'];
            $list = $nominees[$id] ?? [];
            $winner = $winners[$id] ?? null;

            if ($list === [] || ($winners !== [] && $winner === null && (int) $category['is_active'] !== 1)) {
                continue;
            }

            $winnerId = $winner === null ? 0 : (int) $winner['official_nominee_id'];

            if ($winners !== []) {
                if (!isset($list[$winnerId])) {
                    $errors['category_' . $category['slug']] = "{$category['name']} has no published winner among its nominees.";
                    continue;
                }

                $list[$winnerId] = ['title' => (string) $winner['nominee_title'],
                    'parent_title' => $winner['nominee_parent_title'], 'image' => $winner['nominee_image']];
            }

            $runoff = $runoffs[$id] ?? null;
            $counted = $runoff !== null && $runoff['review_decision'] !== 'voided';
            $out[] = [
                'slug' => (string) ($winner['category_slug'] ?? $category['slug']),
                'name' => (string) ($winner['category_name'] ?? $category['name']),
                'accent' => (string) ($winner['category_accent'] ?? $category['accent']),
                'blurb' => (string) $category['blurb'],
                'description' => (string) $category['description'],
                'entry_type' => (string) $category['entry_type'],
                'image' => $category['image'],
                'nominees' => $list,
                'winner_id' => $winnerId,
                'original' => $votes[$id]['original'] ?? [],
                'runoff' => $counted ? ($votes[$id]['runoff'] ?? null) : null,
            ];
        }

        return [$out, $errors];
    }

    private static function assertAdmin(array $user): void {
        Guard::staff($user);

        if (!self::isAdmin($user)) {
            throw new AwardsException('Only an administrator can archive an edition.', 403);
        }
    }

    private static function isAdmin(array $user): bool {
        return (string) ($user['role'] ?? '') === 'admin';
    }
}