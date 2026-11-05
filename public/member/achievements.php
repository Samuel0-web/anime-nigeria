<?php
$page_title       = "Achievements";
$page_description = "Every achievement you've earned on Anime Nigeria.";

$breadcrumbs = [
    ['label' => 'Dashboard', 'url' => '/dashboard'],
    ['label' => 'Profile', 'url' => '/member/profile'],
    ['label' => 'Achievements', 'url' => null],
];

require_once __DIR__ . '/includes/header.php';

// Owner's own page: viewer === member, so the service includes this member's hidden achievements.
$achievementCards   = [];
$achievementsFailed = false;
$achievementsOwner  = true;

try {
    $memberId         = (int) $user['id'];
    $achievementCards = \App\Services\AchievementService::make()->cards($memberId, $memberId);
} catch (\Throwable $e) {
    \App\Core\Logger::error($e);
    $achievementsFailed = true;
}
?>

<main class="akd-content">
    <div class="akd-profile">
        <section class="akd-achievements">
            <div class="akd-section-heading">
                <div class="akd-section-heading__text">
                    <h2 class="akd-section-heading__title">Achievements</h2>
                    <p class="akd-section-heading__subtitle">Every badge you've earned on Anime Nigeria, in one place.</p>
                </div>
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