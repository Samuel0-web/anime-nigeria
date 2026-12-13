<?php
/**
 * Expects $awards (public/member/includes/data/awards-view.php) from the parent view.
 */

$copy   = $awards['copy']['nominations'];
$year   = $awards['edition']['year'] ?? null;
$window = $awards['window'];
$badge  = $awards['phase'] !== null ? ' akd-award-hero__badge--' . $awards['phase'] : '';
$meta   = [];

if ($awards['state'] === 'nominations_scheduled' && $window !== null) {
    $meta[] = ['Opens', akd_award_format_date($window['firstDay']) . ' · 06:00 UTC'];
}

if (!empty($copy['active']) && $window !== null) {
    $meta[] = ['Last day', akd_award_format_date($window['lastDay']) . ' (UTC)'];
    $meta[] = ['Daily window', '06:00 to 24:00 UTC'];
    $meta[] = ['Per category', 'One nomination a day'];
}
?>
<section class="akd-award-status" aria-labelledby="anaa-nominations-heading">
    <div class="akd-award-status__grain" aria-hidden="true"></div>
    <div class="akd-award-status__content">
        <div class="akd-award-status__top">
            <p class="akd-award-status__kicker"><?= $year !== null ? 'ANAA ' . htmlspecialchars((string) $year) : 'Anime Nigeria Anime Awards' ?></p>
            <span class="akd-award-hero__badge<?= htmlspecialchars($badge) ?>">
                <span class="akd-award-hero__badge-dot"></span>
                <?= htmlspecialchars($copy['statusLabel']) ?>
            </span>
        </div>

        <h1 class="akd-award-status__heading" id="anaa-nominations-heading">
            <?= htmlspecialchars(akd_award_text($copy['heading'], $year)) ?>
        </h1>

        <p class="akd-award-status__desc"><?= htmlspecialchars(akd_award_text($copy['description'], $year)) ?></p>

        <?php if ($meta !== []): ?>
            <div class="akd-award-status__meta">
                <?php foreach ($meta as [$label, $value]): ?>
                    <div class="akd-award-status__meta-item">
                        <span class="akd-award-status__meta-label"><?= htmlspecialchars($label) ?></span>
                        <span class="akd-award-status__meta-value"><?= htmlspecialchars($value) ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <?php if (empty($copy['active']) && !empty($copy['ctaLabel']) && !empty($copy['ctaLink'])): ?>
            <div class="akd-award-status__actions">
                <a href="<?= htmlspecialchars($copy['ctaLink']) ?>" class="akd-award-btn akd-award-btn--primary">
                    <?= htmlspecialchars($copy['ctaLabel']) ?>
                </a>
            </div>
        <?php endif; ?>
    </div>
</section>