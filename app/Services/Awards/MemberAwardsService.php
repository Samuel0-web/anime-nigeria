<?php
declare(strict_types=1);

namespace App\Services\Awards;

use App\Database\Database;
use App\Models\AnaaOfficialNominee;
use App\Services\AnnouncementService;

/**
 * Read-only view model for the member Anime Awards pages. The database is the source of truth: the active
 * edition, its categories, the published shortlist, the official ballot and the published winners all come from
 * the existing services. Nothing here is mock data, and nothing exposes a vote count or another member's
 * activity: the only per-member data is the member's own choices today.
 */
final class MemberAwardsService {
    private static ?self $instance = null;

    public function __construct(private EditionService $editions, private CategoryService $categories,
        private ShortlistService $shortlists, private AnaaOfficialNominee $official, private WinnersService $winners,
        private NominationService $nominations, private VotingService $voting, private RunoffService $runoffs,
        private CommunityPickService $picks
    ) {}

    public static function make(): self {
        return self::$instance ??= new self(EditionService::make(), CategoryService::make(), ShortlistService::make(),
            new AnaaOfficialNominee(Database::connection()), WinnersService::make(), NominationService::make(),
            VotingService::make(), RunoffService::make(), CommunityPickService::make());
    }

    /**
     * @param array<string, mixed>|null $user the signed-in member's users row, or null
     * @return array<string, mixed>
     *
     * state is one of: none, coming_soon, nominations_scheduled, nominations_open, nominations_review,
     * voting_scheduled, voting_open, voting_review, winners. phase is coming_soon, nominations, voting or
     * winners (an archived edition reads as winners), or null when there is no active edition.
     */
    public function view(?array $user): array {
        $edition = $this->editions->active();
        $history = $this->history();

        if ($edition === null) {
            return [
                'edition' => null, 'state' => 'none', 'phase' => null, 'status' => null, 'window' => null,
                'categories' => [], 'stats' => null, 'winners' => [], 'communityPicks' => [],
                'history' => $history, 'viewer' => self::viewerBase($user),
            ];
        }

        $phase = (string) $edition['phase'];
        $categories = $this->categoryViews($edition);
        $counts = array_filter(array_column($categories, 'count'), static fn (mixed $n): bool => $n !== null);

        return [
            'edition' => [
                'id' => (int) $edition['id'],
                'year' => (int) $edition['award_year'],
                'description' => $edition['description'],
                'hero' => ['url' => $edition['hero_image_url'], 'alt' => $edition['hero_image_alt']],
                'eligibility' => ['start' => $edition['eligibility']['start'], 'end' => $edition['eligibility']['end']],
            ],
            'state' => self::stateOf($edition),
            'phase' => $phase === 'archived' ? 'winners' : $phase,
            'status' => (string) $edition['status'],
            'window' => self::windowView($edition),
            'categories' => $categories,
            'stats' => ['categories' => count($categories), 'nominees' => $counts === [] ? null : array_sum($counts)],
            'winners' => array_values(array_filter(array_column($categories, 'winner'))),
            'communityPicks' => $this->communityPicks((int) $edition['id']),
            'history' => $history,
            'viewer' => $this->viewer($user, $phase),
        ];
    }

    // =========================================================================
    // State
    // =========================================================================
    private static function stateOf(array $edition): string {
        $status = (string) $edition['status'];

        return match ((string) $edition['phase']) {
            'coming_soon' => 'coming_soon',
            'nominations' => match ($status) {
                'scheduled' => 'nominations_scheduled',
                'active' => 'nominations_open',
                default => 'nominations_review',
            },
            'voting' => match ($status) {
                'scheduled' => 'voting_scheduled',
                'active' => 'voting_open',
                default => 'voting_review',
            },
            default => 'winners',
        };
    }

    /** @return array<string, mixed>|null the current period (nominations or voting) in the shape the pages need */
    private static function windowView(array $edition): ?array {
        $key = in_array($edition['phase'], ['nominations', 'voting'], true) ? (string) $edition['phase'] : null;
        $window = $key === null ? null : ($edition['windows'][$key] ?? null);

        if ($window === null) {
            return null;
        }

        $state = $window['state'] ?? [];

        return [
            'firstDay' => $window['first_day'],
            'lastDay' => $window['last_day'],
            'opensAt' => $window['opens_at'],
            'closesAt' => $window['closed_early_at'] ?? $window['closes_at'],
            'period' => $state['period'] ?? null,
            'accepting' => (bool) ($state['accepting'] ?? false),
            'nextOpensAt' => $state['next_opens_at'] ?? null,
            'windowClosesAt' => $state['window_closes_at'] ?? null,
        ];
    }

    // =========================================================================
    // Categories
    // =========================================================================
    /** @return list<array<string, mixed>> */
    private function categoryViews(array $edition): array {
        $id = (int) $edition['id'];
        $phase = (string) $edition['phase'];
        $entries = [];
        $nominees = [];
        $winners = [];

        // The shortlist is visible to members only once it is published, and only while nominations run.
        if ($phase === 'nominations' && $edition['shortlist_published_at'] !== null) {
            foreach ($this->shortlists->list($id)['categories'] ?? [] as $row) {
                $entries[(int) $row['category']['id']] = array_map(
                    fn (array $c): array => $this->entryView((string) $row['category']['entry_type'], $c),
                    $row['candidates']
                );
            }
        }

        // The official ballot exists once voting starts and stays for the winners phase.
        if (in_array($phase, ['voting', 'winners', 'archived'], true)) {
            foreach ($this->official->forEdition($id) as $row) {
                $nominees[(int) $row['category_id']][] = [
                    'id' => (string) $row['id'],
                    'title' => (string) $row['title'],
                    'subtitle' => (string) ($row['parent_title'] ?? ''),
                    'image' => AnnouncementService::resolveImageUrl($row['image']),
                ];
            }
        }

        if ($edition['winners_published_at'] !== null) {
            foreach ($this->winners->winners($id)['winners'] ?? [] as $item) {
                $winners[(string) $item['category']['slug']] = self::winnerView($item);
            }
        }

        $out = [];

        foreach ($this->categories->list($id)['items'] ?? [] as $category) {
            if (!$category['is_active']) {
                continue;
            }

            $categoryId = (int) $category['id'];
            $ballot = $nominees[$categoryId] ?? [];
            $shortlist = $entries[$categoryId] ?? [];
            $slug = (string) $category['slug'];

            $out[] = [
                'slug' => $slug,
                'name' => (string) $category['name'],
                'blurb' => (string) $category['blurb'],
                'description' => (string) $category['description'],
                'accent' => (string) $category['accent'],
                'image' => $category['image_url'],
                'featured' => (bool) $category['featured'],
                'entryType' => (string) $category['entry_type'],
                'count' => $ballot !== [] ? count($ballot) : ($shortlist !== [] ? count($shortlist) : null),
                'entries' => $shortlist,
                'nominees' => $ballot,
                'winner' => $winners[$slug] ?? null,
            ];
        }

        return $out;
    }

    /** @param array<string, mixed> $candidate a presented shortlist candidate */
    private function entryView(string $type, array $candidate): array {
        return [
            'id' => (string) $candidate['id'],
            'title' => (string) $candidate['title'],
            'subtitle' => self::subtitle($type, $candidate),
            'image' => $candidate['image_url'],
        ];
    }

    /** The secondary line under a candidate's title. Attribute keys are read only when they exist as text. */
    private static function subtitle(string $type, array $candidate): string {
        $attributes = is_array($candidate['attributes'] ?? null) ? $candidate['attributes'] : [];
        $keys = ['anime' => ['studio', 'format'], 'openingEnding' => ['artist']][$type] ?? [];
        $parts = [];

        if ($type !== 'anime' && !empty($candidate['parent_title'])) {
            $parts[] = (string) $candidate['parent_title'];
        }

        foreach ($keys as $key) {
            $value = $attributes[$key] ?? null;

            if (is_string($value) && trim($value) !== '') {
                $parts[] = trim($value);
            }
        }

        return implode(' • ', $parts);
    }

    // =========================================================================
    // Community Picks
    // =========================================================================
    /**
     * The admin's Community Picks of the edition, in the admin's order. They are editorial: independent of
     * nominations, votes and winners, and shown in every phase once there is at least one. The image is what
     * members see. The accent only colours the card when the entry has no image, and a pick without one
     * falls back to gold. The label is the card's tag, and there is no tag without a label.
     *
     * @return list<array{title: string, subtitle: string, category: string, accent: string, image: ?string}>
     */
    private function communityPicks(int $editionId): array {
        $out = [];

        foreach ($this->picks->forMember($editionId) as $pick) {
            $out[] = [
                'title' => $pick['title'],
                'subtitle' => self::subtitle($pick['entry_type'], $pick),
                'category' => (string) ($pick['label'] ?? ''),
                'accent' => $pick['accent'] ?? 'gold',
                'image' => $pick['image_url'],
            ];
        }

        return $out;
    }

    // =========================================================================
    // Winners and history
    // =========================================================================
    /** @param array<string, mixed> $item one entry of WinnersService::winners() */
    private static function winnerView(array $item): array {
        return [
            'slug' => (string) $item['category']['slug'],
            'category' => (string) $item['category']['name'],
            'accent' => (string) $item['category']['accent'],
            'title' => (string) $item['nominee']['title'],
            'subtitle' => (string) ($item['nominee']['parent_title'] ?? ''),
            'image' => $item['nominee']['image_url'],
            'year' => (int) $item['year'],
        ];
    }

    /** Archived editions, newest first, read only from their frozen snapshots. A damaged one is left out. */
    private function history(): array {
        $image = static fn (?string $path): ?string => AnnouncementService::resolveImageUrl($path);
        $out = [];

        foreach (ArchiveReader::make()->all() as $snapshot) {
            $year = (int) $snapshot['edition']['year'];
            $winners = [];
            $categories = [];

            foreach ($snapshot['categories'] as $category) {
                $nominees = [];

                foreach ($category['nominees'] as $nominee) {
                    $nominees[] = [
                        'title' => (string) $nominee['title'],
                        'subtitle' => (string) ($nominee['parent_title'] ?? ''),
                        'image' => $image($nominee['image']),
                        'winner' => (bool) $nominee['winner'],
                    ];
                }

                $winner = $nominees[0]; // the snapshot always lists the winner first
                $winners[] = [
                    'slug' => (string) $category['slug'],
                    'category' => (string) $category['name'],
                    'accent' => (string) $category['accent'],
                    'title' => $winner['title'],
                    'subtitle' => $winner['subtitle'],
                    'image' => $winner['image'],
                    'year' => $year,
                ];
                $categories[] = [
                    'slug' => (string) $category['slug'],
                    'name' => (string) $category['name'],
                    'blurb' => (string) $category['blurb'],
                    'description' => (string) $category['description'],
                    'accent' => (string) $category['accent'],
                    'image' => $image($category['image']),
                    'nominees' => $nominees,
                ];
            }

            $hero = $snapshot['edition']['hero'] ?? [];
            $out[] = [
                'year' => $year,
                'hero' => [
                    'url' => $image($hero['image'] ?? null),
                    'alt' => (string) ($hero['alt'] ?? ''),
                ],
                'featured' => self::featuredSlug($categories),
                'winners' => $winners,
                'categories' => $categories,
            ];
        }

        return $out;
    }

    /**
     * The category to feature for one archived edition, chosen from the snapshot alone (no admin setting):
     * Anime of the Year when the edition has it, otherwise the first category whose winner has artwork,
     * otherwise simply the first category.
     *
     * @param list<array<string, mixed>> $categories
     */
    private static function featuredSlug(array $categories): ?string {
        $key = static fn (string $text): string => trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($text)), '-');
        $preferred = ['anime-of-the-year', 'best-anime-of-the-year', 'best-anime', 'anime-of-year'];

        foreach ($preferred as $wanted) {
            foreach ($categories as $category) {
                if ($key((string) $category['slug']) === $wanted || $key((string) $category['name']) === $wanted) {
                    return (string) $category['slug'];
                }
            }
        }

        foreach ($categories as $category) {
            if (!empty($category['nominees'][0]['image'])) {
                return (string) $category['slug'];
            }
        }

        return isset($categories[0]) ? (string) $categories[0]['slug'] : null;
    }

    // =========================================================================
    // The member's own activity
    // =========================================================================
    /**
     * What the member's own vote card shows: their most recent saved vote in each category of the running edition
     * (voting or winners phase), in the category order. Their own picks only: no counts, no other members. Empty
     * when signed out, outside those phases, or when they have no saved votes.
     *
     * @param array<string, mixed>|null $user
     * @return list<array{slug: string, category: string, nominee: array{id: string, title: string, subtitle: string, image: ?string}}>
     */
    public function myVotes(?array $user): array {
        if ($user === null) {
            return [];
        }

        $latest = $this->voting->latest($user);
        $edition = $latest === [] ? null : $this->editions->active();

        return $edition === null ? [] : self::pickMyVotes($this->categoryViews($edition), $latest);
    }

    /**
     * @param list<array<string, mixed>> $categories as built by categoryViews()
     * @param array<string, int> $latest category slug => official nominee id
     * @return list<array{slug: string, category: string, nominee: array{id: string, title: string, subtitle: string, image: ?string}}>
     */
    private static function pickMyVotes(array $categories, array $latest): array {
        $out = [];

        foreach ($categories as $category) {
            $id = $latest[(string) $category['slug']] ?? null;

            if ($id === null) {
                continue;
            }

            foreach ($category['nominees'] as $nominee) {
                if ($nominee['id'] === (string) $id) {
                    $out[] = ['slug' => (string) $category['slug'], 'category' => (string) $category['name'], 'nominee' => $nominee];
                    break;
                }
            }
        }

        return $out;
    }

    private static function viewerBase(?array $user): array {
        return ['signedIn' => $user !== null, 'nominatedToday' => [], 'votedToday' => [], 'runoffs' => []];
    }

    private function viewer(?array $user, string $phase): array {
        $viewer = self::viewerBase($user);

        if ($user === null) {
            return $viewer;
        }

        if ($phase === 'nominations') {
            foreach ($this->nominations->status($user)['submitted_today'] ?? [] as $slug => $nominee) {
                $viewer['nominatedToday'][(string) $slug] = (string) $nominee;
            }
        }

        if ($phase === 'voting') {
            foreach ($this->voting->status($user)['voted_today'] ?? [] as $slug => $nominee) {
                $viewer['votedToday'][(string) $slug] = (string) $nominee;
            }

            foreach ($this->runoffs->status($user)['runoffs'] ?? [] as $runoff) {
                $viewer['runoffs'][] = [
                    'slug' => (string) $runoff['slug'],
                    'name' => (string) $runoff['name'],
                    'voterScope' => (string) $runoff['voter_scope'],
                    'eligible' => (bool) $runoff['eligible'],
                    'accepting' => (bool) $runoff['accepting'],
                    'period' => (string) $runoff['period'],
                    'nextOpensAt' => $runoff['next_opens_at'],
                    'windowClosesAt' => $runoff['window_closes_at'],
                    'votedToday' => $runoff['voted_today'] === null ? null : (string) $runoff['voted_today'],
                    'ballot' => array_map(static fn (array $n): array => [
                        'id' => (string) $n['id'],
                        'title' => (string) $n['title'],
                        'subtitle' => (string) ($n['parent_title'] ?? ''),
                        'image' => $n['image_url'],
                    ], $runoff['ballot']),
                ];
            }
        }

        return $viewer;
    }
}