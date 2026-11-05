<?php
require_once __DIR__ . '/includes/data/players.php';

$viewedUsername = trim($username ?? '');
$player = $viewedUsername !== '' ? akdFindPlayerByUsername($viewedUsername) : null;

if (!$player) {
    http_response_code(404);
    $page_title       = "Player Not Found";
    $page_description = "This player couldn't be found.";
    $breadcrumbs = [
        ['label' => 'Dashboard', 'url' => '/dashboard'],
        ['label' => 'Leaderboard', 'url' => '/member/leaderboard'],
        ['label' => 'Player', 'url' => null],
        ['label' => 'Player Not Found', 'url' => null],
    ];

    require_once __DIR__ . '/includes/header.php';
    ?>
    <main class="akd-content">
        <div class="akd-profile">
            <section class="akd-empty-state">
                <i class="fa-solid fa-user-slash akd-empty-state__icon"></i>
                <h2 class="akd-empty-state__title">Player not found</h2>
                <p class="akd-empty-state__desc">We couldn't find a member with that username.</p>
                <a href="/member/leaderboard" class="akd-btn akd-btn--primary">Back to Leaderboard</a>
            </section>
        </div>
    </main>
    <?php
    require_once __DIR__ . '/includes/footer.php';
    exit;
}

$profile = akdBuildPlayerProfile($player);

$page_title       = "{$profile['fullname']}'s Achievements";
$page_description = "Every achievement @{$profile['username']} has earned.";

$playerUrl = '/member/player/' . rawurlencode($profile['username']);

$breadcrumbs = [
    ['label' => 'Dashboard', 'url' => '/dashboard'],
    ['label' => 'Leaderboard', 'url' => '/member/leaderboard'],
    ['label' => 'Player', 'url' => null],
    ['label' => $profile['fullname'], 'url' => $playerUrl],
    ['label' => 'Achievements', 'url' => null],
];

require_once __DIR__ . '/includes/header.php';

$achievementCards    = [];
$achievementsFailed  = false;
$achievementMemberId = akdResolveAchievementMemberId($player);
$achievementsOwner   = $achievementMemberId !== null && $achievementMemberId === (int) $user['id'];

if ($achievementMemberId !== null) {
    try {
        $achievementCards = \App\Services\AchievementService::make()->cards($achievementMemberId, (int) $user['id']);
    } catch (\Throwable $e) {
        \App\Core\Logger::error($e);
        $achievementsFailed = true;
    }
}
?>

<main class="akd-content">
    <div class="akd-profile">
        <section class="akd-achievements">
            <div class="akd-section-heading">
                <div class="akd-section-heading__text">
                    <h2 class="akd-section-heading__title">Achievements</h2>
                    <p class="akd-section-heading__subtitle">Every badge <?= htmlspecialchars($profile['fullname']) ?> has earned on Anime Nigeria.</p>
                </div>
                <a href="<?= htmlspecialchars($playerUrl) ?>" class="akd-section-heading__action"><i class="fa-solid fa-arrow-left"></i> Back to profile</a>
            </div>

            <?php if ($achievementCards === []): ?>
                <?php require __DIR__ . '/includes/partials/achievement-empty.php'; ?>
            <?php else: ?>
                <div class="akd-achievements-grid">
                    <?php foreach ($achievementCards as $card): ?>
                        <?php require __DIR__ . '/includes/partials/achievement-card.php'; ?>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    </div>
</main>

<?php require_once __DIR__ . '/includes/footer.php'; ?>