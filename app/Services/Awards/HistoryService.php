<?php
declare(strict_types=1);

namespace App\Services\Awards;

use App\Database\Database;
use App\Models\AnaaCategory;
use App\Models\AnaaEdition;
use App\Models\AnaaOfficialNominee;
use App\Models\AnaaPhaseTransition;
use App\Models\AnaaResults;
use App\Models\AnaaWinner;
use App\Services\AnnouncementService;

/**
 * The read-only history behind the Overview's Phases and Winners & history tabs. It only reads. Per-category
 * totals and per-nominee counts of past editions are private to the admin role: they are built here only for
 * an admin, so a moderator's payload never contains them, and nothing here is for members or the public.
 */
final class HistoryService {
    private const ISO = 'Y-m-d\TH:i:s\Z';
    private const AUDIT_URL = '/admin/audit-logs';

    private static ?self $instance = null;

    public function __construct(private AnaaEdition $editions, private AnaaPhaseTransition $transitions,
        private AnaaWinner $winners, private AnaaResults $results, private AnaaCategory $categories,
        private AnaaOfficialNominee $official
    ) {}

    public static function make(): self {
        $db = Database::connection();

        return self::$instance ??= new self(new AnaaEdition($db), new AnaaPhaseTransition($db), new AnaaWinner($db),
            new AnaaResults($db), new AnaaCategory($db), new AnaaOfficialNominee($db));
    }

    // =========================================================================
    // Phases: every transition of every edition, newest edition first
    // =========================================================================
    public function phases(array $user): array {
        return Result::run(function () use ($user): array {
            Guard::staff($user);
            $editions = [];

            foreach ($this->editions->all() as $edition) {
                $transitions = [];

                foreach ($this->transitions->forEdition((int) $edition['id']) as $row) {
                    $transitions[] = [
                        'from' => (string) $row['from_phase'],
                        'to' => (string) $row['to_phase'],
                        'actor' => $row['actor_label'] === null || $row['actor_label'] === '' ? null : (string) $row['actor_label'],
                        'at' => gmdate(self::ISO, (int) $row['created_ts']),
                    ];
                }

                $editions[] = [
                    'id' => (int) $edition['id'],
                    'year' => (int) $edition['award_year'],
                    'active' => $edition['is_active'] !== null && (int) $edition['is_active'] === 1,
                    'phase' => (string) $edition['phase'],
                    'transitions' => $transitions,
                ];
            }

            // The audit viewer is admin-only, so only an admin is given its address.
            return Result::ok(['editions' => $editions, 'audit_url' => self::isAdmin($user) ? self::AUDIT_URL : null]);
        });
    }

    // =========================================================================
    // Winners & history
    // =========================================================================
    public function history(array $user): array {
        return Result::run(function () use ($user): array {
            Guard::staff($user);
            $admin = self::isAdmin($user);
            $items = [];

            foreach ($this->editions->all() as $edition) {
                $id = (int) $edition['id'];

                if ($edition['winners_published_at'] === null) {
                    continue;
                }

                $rows = $this->winners->forEdition($id);

                if ($rows === []) {
                    continue;
                }

                $active = $edition['is_active'] !== null && (int) $edition['is_active'] === 1;
                $item = [
                    'id' => $id,
                    'year' => (int) $edition['award_year'],
                    'active' => $active,
                    'published_at' => DailyWindow::parse((string) $edition['winners_published_at'])->format(self::ISO),
                    'winners' => array_map(static fn (array $w): array => [
                        'category' => (string) $w['category_name'],
                        'slug' => (string) $w['category_slug'],
                        'accent' => (string) $w['category_accent'],
                        'title' => (string) $w['nominee_title'],
                        'parent_title' => $w['nominee_parent_title'] === null ? null : (string) $w['nominee_parent_title'],
                        'image_url' => AnnouncementService::resolveImageUrl($w['nominee_image']),
                    ], $rows),
                ];

                // Past editions only: the active edition's numbers live in Review & results.
                if ($admin && (string) $edition['phase'] === 'archived') {
                    $item['snapshot'] = ArchiveReader::make()->verify($id);
                }

                $items[] = $item;
            }

            return Result::ok(['items' => $items, 'can_view_totals' => $admin]);
        });
    }

    /**
     * The numbers of the revision the winners were published from.
     *
     * @param list<array<string, mixed>> $winners
     * @return array<string, mixed>|null
     */
    private function totals(int $editionId, array $winners): ?array {
        $revisionId = (int) ($winners[0]['revision_id'] ?? 0);

        if ($revisionId === 0) {
            $latest = $this->results->latestRevision($editionId);
            $revisionId = $latest === null ? 0 : (int) $latest['id'];
        }

        if ($revisionId === 0) {
            return null;
        }

        $number = null;

        foreach ($this->results->revisions($editionId) as $revision) {
            if ((int) $revision['id'] === $revisionId) {
                $number = (int) $revision['revision'];
            }
        }

        $titles = [];

        foreach ($this->official->forEdition($editionId) as $row) {
            $titles[(int) $row['id']] = (string) $row['title'];
        }

        $stages = [];

        foreach ($this->results->nominees($revisionId) as $row) {
            $stages[(int) $row['category_id']][(string) $row['stage']][] = [
                'id' => (int) $row['official_nominee_id'],
                'title' => $titles[(int) $row['official_nominee_id']] ?? '',
                'votes' => (int) $row['votes'],
                'distinct_voters' => (int) $row['distinct_voters'],
                'rank' => (int) $row['rank_position'],
                'percent' => (float) $row['percent'],
            ];
        }

        $names = [];

        foreach ($this->categories->forEdition($editionId) as $category) {
            $names[(int) $category['id']] = ['slug' => (string) $category['slug'], 'name' => (string) $category['name']];
        }

        $categories = [];

        foreach ($this->results->categories($revisionId) as $row) {
            $categoryId = (int) $row['category_id'];
            $categories[] = [
                'category' => $names[$categoryId] ?? ['slug' => '', 'name' => ''],
                'total_votes' => (int) $row['total_votes'],
                'distinct_voters' => (int) $row['distinct_voters'],
                'outcome' => (string) $row['outcome'],
                'leader' => $row['leader_nominee_id'] === null ? null : (int) $row['leader_nominee_id'],
                'nominees' => $stages[$categoryId]['original'] ?? [],
                'runoff' => $stages[$categoryId]['runoff'] ?? null,
            ];
        }

        return ['revision' => $number, 'categories' => $categories];
    }

    private static function isAdmin(array $user): bool {
        return (string) ($user['role'] ?? '') === 'admin';
    }
}