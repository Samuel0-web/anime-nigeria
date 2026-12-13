<?php
/** @var array<string, mixed> $awards */
/**
 * Expects $awards (public/member/includes/data/awards-view.php) from the parent view.
 */

$copy   = $awards['copy']['voting'];
$year   = $awards['edition']['year'] ?? null;
$badge  = $awards['phase'] !== null ? ' akd-award-hero__badge--' . $awards['phase'] : '';
$overview = '/member/awards/overview';
?>
<section class="akd-award-status" aria-labelledby="anaa-voting-heading">
    <div class="akd-award-status__grain" aria-hidden="true"></div>
    <div class="akd-award-status__content">
        <div class="akd-award-status__top">
            <p class="akd-award-status__kicker"><?= $year !== null ? 'ANAA ' . htmlspecialchars((string) $year) : 'Anime Nigeria Anime Awards' ?></p>
            <span class="akd-award-hero__badge<?= htmlspecialchars($badge) ?>">
                <span class="akd-award-hero__badge-dot"></span>
                <?= htmlspecialchars($copy['statusLabel']) ?>
            </span>
        </div>

        <h1 class="akd-award-status__heading" id="anaa-voting-heading">
            <?= htmlspecialchars(akd_award_text($copy['heading'], $year)) ?>
        </h1>

        <p class="akd-award-status__desc"><?= htmlspecialchars(akd_award_text($copy['description'], $year)) ?></p>

        <div class="akd-award-status__actions">
            <?php if (!empty($copy['ctaLabel']) && !empty($copy['ctaLink'])): ?>
                <a href="<?= htmlspecialchars($copy['ctaLink']) ?>" class="akd-award-btn akd-award-btn--primary">
                    <?= htmlspecialchars($copy['ctaLabel']) ?>
                </a>
            <?php endif; ?>
            <?php if (($copy['ctaLink'] ?? null) !== $overview): ?>
                <a href="<?= $overview ?>" class="akd-award-btn akd-award-btn--ghost">ANAA Overview</a>
            <?php endif; ?>
        </div>
    </div>
</section>