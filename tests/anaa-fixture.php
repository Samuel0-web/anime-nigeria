<?php
declare(strict_types=1);

use App\Services\Awards\CatalogueService;
use App\Services\Awards\CategoryService;
use App\Services\Awards\DailyWindow;
use App\Services\Awards\EditionService;
use App\Services\Awards\NominationReviewService;
use App\Services\Awards\PhaseService;
use App\Services\Awards\ShortlistService;

/**
 * Builds an edition all the way to the Voting phase through the real services: two categories, three
 * candidates each, nominations 3/2/1 so exactly two nominees per category reach the ballot, a voting
 * period of $year-02-01 to $year-02-05, and the runoff rules saved. The new edition must become the
 * active one, so no other edition may be active.
 *
 * @param array<string, mixed> $staff an admin or moderator users row
 * @return array{edition_id: int, categories: array<string, int>, nominees: array<string, list<int>>, voters: list<array<string, mixed>>}
 */
function anaaVotingFixture(PDO $pdo, array $staff, int $year, int $voterCount, string $emailDomain, string $prefix): array {
    if ($voterCount < 3) {
        throw new InvalidArgumentException('The fixture needs at least 3 voters.');
    }

    $voters = [];
    $insert = $pdo->prepare('INSERT INTO users (fullname, email, email_verified_at) VALUES (?, ?, ?)');

    for ($i = 0; $i < $voterCount; $i++) {
        $insert->execute(["Voter{$i}", "voter{$i}-" . bin2hex(random_bytes(3)) . "@{$emailDomain}", '2026-01-01 00:00:00']);
        $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ?');
        $stmt->execute([(int) $pdo->lastInsertId()]);
        $voters[] = $stmt->fetch();
    }

    $editions = EditionService::make();
    $created = $editions->create(['award_year' => $year, 'eligibility_start' => '2025-01-01', 'eligibility_end' => '2025-12-31'], $staff);

    if (!$created['success'] || !$created['edition']['is_active']) {
        throw new RuntimeException('The fixture edition must become the active one. Deactivate other editions first.');
    }

    $editionId = (int) $created['edition']['id'];
    $catalogue = CatalogueService::make();
    $entries = [];

    foreach (range(1, 6) as $i) {
        $entries[$i] = (int) $catalogue->create(['entry_type' => 'anime', 'title' => "ZZ Fx {$prefix} {$i}", 'release_date' => '2025-05-05'], [], $staff)['entry']['id'];
    }

    $catalogue->setEligibilityBulk($editionId, array_values($entries), true, $staff);
    $categoryService = CategoryService::make();
    $shortlist = ShortlistService::make();
    $slugs = ["{$prefix}-a", "{$prefix}-b"];
    $categories = [];

    foreach ($slugs as $index => $slug) {
        $categories[$slug] = (int) $categoryService->create($editionId, ['name' => strtoupper($slug), 'slug' => $slug,
            'entry_type' => 'anime', 'shortlist_limit' => 3, 'official_limit' => 2], [], $staff)['category']['id'];
        $shortlist->add($categories[$slug], [$entries[$index * 3 + 1], $entries[$index * 3 + 2], $entries[$index * 3 + 3]], $staff);
    }

    $shortlist->publish($editionId, $staff);
    $pdo->prepare("INSERT INTO anaa_phase_windows (edition_id, phase, first_day, last_day, opens_at, closes_at)
        VALUES (?, 'nominations', ?, ?, ?, ?)")
        ->execute([$editionId, "{$year}-01-10", "{$year}-01-12", "{$year}-01-10 06:00:00", "{$year}-01-13 00:00:00"]);
    $started = PhaseService::make()->startNominations($editionId, $staff);

    if (!$started['success']) {
        throw new RuntimeException('startNominations failed: ' . json_encode($started));
    }

    // Candidate 0 gets 3 nominations, candidate 1 gets 2, candidate 2 gets 1, so the first two qualify.
    $nominate = $pdo->prepare('INSERT INTO anaa_nominations (edition_id, category_id, potential_nominee_id, user_id, nomination_day) VALUES (?, ?, ?, ?, ?)');
    $plan = [[0, "{$year}-01-10", [0, 1, 2]], [1, "{$year}-01-11", [0, 1]], [2, "{$year}-01-12", [0]]];

    foreach ($categories as $categoryId) {
        $candidates = $pdo->prepare('SELECT id FROM anaa_potential_nominees WHERE category_id = ? ORDER BY position, id');
        $candidates->execute([$categoryId]);
        $ids = array_map('intval', $candidates->fetchAll(PDO::FETCH_COLUMN));

        foreach ($plan as [$candidate, $day, $who]) {
            foreach ($who as $voter) {
                $nominate->execute([$editionId, $categoryId, $ids[$candidate], (int) $voters[$voter]['id'], $day]);
            }
        }
    }

    $clock = DailyWindow::parse("{$year}-01-20 12:00:00");
    $review = NominationReviewService::make();
    $generated = $review->generateSnapshot($editionId, $staff, $clock);
    $prepared = $review->prepareConfirm($editionId, $staff, [], $clock);

    if (!$generated['success'] || !isset($prepared['context'])) {
        throw new RuntimeException('Ranking or confirmation could not be prepared: ' . json_encode([$generated, $prepared]));
    }

    $review->commitConfirm($prepared['context'], $staff, $clock);
    $runoff = $editions->saveRunoff($editionId, ['voter_scope' => 'all_members', 'duration_days' => 3, 'fallback_method' => 'admin_selection'], $staff);
    $window = PhaseService::make()->saveWindow($editionId, 'voting', ['first_day' => "{$year}-02-01", 'last_day' => "{$year}-02-05"], $staff);
    $voting = $review->startVoting($editionId, $staff, $clock);

    if (!$runoff['success'] || !$window['success'] || !$voting['success']) {
        throw new RuntimeException('Could not open voting: ' . json_encode([$runoff, $window, $voting]));
    }

    $nominees = [];

    foreach ($categories as $slug => $categoryId) {
        $stmt = $pdo->prepare('SELECT id FROM anaa_official_nominees WHERE category_id = ? ORDER BY position, id');
        $stmt->execute([$categoryId]);
        $nominees[$slug] = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    return ['edition_id' => $editionId, 'categories' => $categories, 'nominees' => $nominees, 'voters' => $voters];
}

/** Removes everything the fixture and the scripts that use it create. Child tables first (every award key is RESTRICT). */
function anaaCleanupFixture(PDO $pdo, int $year, string $emailDomain): void {
    try {
        foreach ($pdo->query('SELECT id FROM anaa_editions WHERE award_year = ' . (int) $year)->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $id = (int) $id;
            $revisions = "SELECT id FROM anaa_result_revisions WHERE edition_id = {$id}";
            $pdo->exec("DELETE FROM anaa_winners WHERE edition_id = {$id}");
            $pdo->exec("DELETE FROM anaa_winner_resolutions WHERE edition_id = {$id}");
            $pdo->exec("DELETE FROM anaa_results WHERE revision_id IN ({$revisions})");
            $pdo->exec("DELETE FROM anaa_result_categories WHERE revision_id IN ({$revisions})");
            $pdo->exec("DELETE FROM anaa_runoff_votes WHERE edition_id = {$id}");
            $pdo->exec("DELETE FROM anaa_runoff_nominees WHERE runoff_id IN (SELECT id FROM anaa_runoffs WHERE edition_id = {$id})");
            $pdo->exec("DELETE FROM anaa_runoffs WHERE edition_id = {$id}");
            $pdo->exec("DELETE FROM anaa_result_revisions WHERE edition_id = {$id}");
            $pdo->exec("DELETE FROM anaa_vote_invalidations WHERE edition_id = {$id}");

            foreach (['anaa_votes', 'anaa_official_nominees', 'anaa_nomination_snapshots', 'anaa_nominations',
                'anaa_potential_nominees', 'anaa_phase_transitions', 'anaa_phase_windows', 'anaa_entry_eligibility',
                'anaa_categories', 'anaa_edition_snapshots'] as $table) {
                $pdo->exec("DELETE FROM {$table} WHERE edition_id = {$id}");
            }

            $pdo->exec("DELETE FROM anaa_editions WHERE id = {$id}");
        }

        $pdo->exec("DELETE FROM anaa_entries WHERE title LIKE 'ZZ Fx%'");
        $like = $pdo->quote('%@' . $emailDomain);

        foreach ($pdo->query("SELECT id FROM users WHERE email LIKE {$like}")->fetchAll(PDO::FETCH_COLUMN) as $userId) {
            $pdo->exec('DELETE FROM step_up_challenges WHERE user_id = ' . (int) $userId);
            $pdo->exec('DELETE FROM login_sessions WHERE user_id = ' . (int) $userId);
            $pdo->exec('DELETE FROM users WHERE id = ' . (int) $userId);
        }
    } catch (Throwable $e) {
        fwrite(STDERR, "CLEANUP FAILED, remove award_year {$year} and the @{$emailDomain} users by hand: {$e->getMessage()}\n");
    }
}