<?php
/**
 * Expects $awards (public/member/includes/data/awards-view.php) and $winnersPage (this page's wording) from
 * the parent view.
 *
 * @var array<string, mixed> $awards
 * @var array{statusLabel: string, description: string, ctaLabel?: string|null, ctaLink?: string|null} $winnersPage
 */

$year    = $awards['edition']['year'] ?? null;
$heroImg = $awards['edition']['hero']['url'] ?? null;
$badge   = $awards['phase'] !== null ? ' akd-award-hero__badge--' . $awards['phase'] : '';
?>
<section class="akd-award-hero akd-award-hero--winners" aria-labelledby="anaa-winners-hero-heading">
    <div class="akd-award-hero__art" aria-hidden="true">
        <?php if (!empty($heroImg)): ?>
            <img src="<?= htmlspecialchars($heroImg) ?>" alt="" class="akd-award-hero__art-img">
        <?php endif; ?>
        <div class="akd-award-hero__art-fade"></div>
    </div>

    <div class="akd-award-hero__grain" aria-hidden="true"></div>

    <div class="akd-award-hero__content">
        <div class="akd-award-hero__top">
            <p class="akd-award-hero__kicker">Anime Nigeria Anime Awards</p>
            <span class="akd-award-hero__badge<?= htmlspecialchars($badge) ?>">
                <span class="akd-award-hero__badge-dot"></span>
                <?= htmlspecialchars($winnersPage['statusLabel']) ?>
            </span>
        </div>

        <h1 class="akd-award-hero__headline" id="anaa-winners-hero-heading">
            <?= $year !== null ? 'ANAA ' . htmlspecialchars((string) $year) : 'Anime Awards' ?><br>The Winners
        </h1>

        <p class="akd-award-hero__desc"><?= htmlspecialchars(akd_award_text($winnersPage['description'], $year)) ?></p>

        <?php if (!empty($winnersPage['ctaLabel']) && !empty($winnersPage['ctaLink'])): ?>
            <div class="akd-award-hero__actions">
                <a href="<?= htmlspecialchars($winnersPage['ctaLink']) ?>" class="akd-award-btn akd-award-btn--primary">
                    <?= htmlspecialchars($winnersPage['ctaLabel']) ?>
                </a>
            </div>
        <?php endif; ?>
    </div>
</section>