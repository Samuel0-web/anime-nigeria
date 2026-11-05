<?php
/**
 * Empty or unavailable state for achievement lists (reuses .akd-empty-state).
 *
 * Optional inputs set by the caller before require:
 * @var bool $achievementsFailed The service call threw (logged); show "unavailable", not "empty".
 * @var bool $achievementsOwner  The viewer is looking at their own achievements.
 */
$achievementsFailed = !empty($achievementsFailed);
$achievementsOwner  = !empty($achievementsOwner);

if ($achievementsFailed) {
    $emptyIcon  = 'fa-solid fa-triangle-exclamation';
    $emptyTitle = 'Achievements unavailable';
    $emptyDesc  = "We couldn't load achievements right now. Please try again shortly.";
} elseif ($achievementsOwner) {
    $emptyIcon  = 'fa-solid fa-medal';
    $emptyTitle = 'No achievements yet';
    $emptyDesc  = 'Your first achievement will appear here as soon as you earn it.';
} else {
    $emptyIcon  = 'fa-solid fa-medal';
    $emptyTitle = 'No achievements to show';
    $emptyDesc  = "This player's achievements aren't available.";
}
?>
<div class="akd-empty-state">
    <i class="<?= htmlspecialchars($emptyIcon) ?> akd-empty-state__icon" aria-hidden="true"></i>
    <h3 class="akd-empty-state__title"><?= htmlspecialchars($emptyTitle) ?></h3>
    <p class="akd-empty-state__desc"><?= htmlspecialchars($emptyDesc) ?></p>
</div>