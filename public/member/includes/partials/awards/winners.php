<?php
/** @var array<string, mixed> $awards */
/**
 * The most recent finished edition's winners. Expects $awards (public/member/includes/data/awards-view.php) from
 * the parent view. Not shown until an edition has published winners.
 */

$history = $awards['history'];

if ($history === []) {
    return;
}

$latest = $history[0];
?>
<section class="akd-award-section akd-award-section--winners" aria-labelledby="anaa-winners-heading">
    <header class="akd-award-section__header">
        <div class="akd-award-section__heading-group">
            <p class="akd-award-section__eyebrow">Award History</p>
            <h2 class="akd-award-section__title" id="anaa-winners-heading"><?= htmlspecialchars((string) $latest['year']) ?> Winners</h2>
        </div>
        <a href="/member/awards/winners" class="akd-award-section__link">
            View all winners <i class="fa-solid fa-arrow-right" aria-hidden="true"></i>
        </a>
    </header>

    <div class="akd-award-winners">
        <?php foreach ($latest['winners'] as $winner): ?>
            <div class="akd-award-winner akd-award-winner--<?= htmlspecialchars($winner['accent']) ?>">
                <?php if (!empty($winner['image'])): ?>
                    <img src="<?= htmlspecialchars($winner['image']) ?>" alt="" class="akd-award-winner__img" aria-hidden="true">
                <?php endif; ?>
                <span class="akd-award-winner__gradient" aria-hidden="true"></span>
                <i class="fa-solid fa-trophy akd-award-winner__icon" aria-hidden="true"></i>
                <span class="akd-award-winner__category"><?= htmlspecialchars($winner['category']) ?></span>
                <span class="akd-award-winner__title"><?= htmlspecialchars($winner['subtitle'] !== '' ? $winner['title'] . ', ' . $winner['subtitle'] : $winner['title']) ?></span>
            </div>
        <?php endforeach; ?>
    </div>
</section>