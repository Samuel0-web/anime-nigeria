<?php
/** @var array<string, mixed> $awards */
/**
 * Expects $awards (public/member/includes/data/awards-view.php) from the parent view.
 */

$edition = $awards['edition'];
$copy    = $awards['copy'];
$stats   = $awards['stats'];
$year    = $edition['year'] ?? null;
$heroImg = $edition['hero']['url'] ?? null;
$badge   = $awards['phase'] !== null ? ' akd-award-hero__badge--' . $awards['phase'] : '';
?>
<section class="akd-award-hero" aria-labelledby="anaa-hero-heading">
    <div class="akd-award-hero__art" aria-hidden="true">
        <?php if (!empty($heroImg)): ?>
            <img src="<?= htmlspecialchars($heroImg) ?>" alt="" class="akd-award-hero__art-img">
        <?php endif; ?>
        <div class="akd-award-hero__art-fade"></div>
        <div class="akd-award-hero__art-glow"></div>
    </div>
    <div class="akd-award-hero__grain" aria-hidden="true"></div>

    <div class="akd-award-hero__content">
        <div class="akd-award-hero__top">
            <p class="akd-award-hero__kicker">Anime Nigeria Anime Awards</p>
            <span class="akd-award-hero__badge<?= htmlspecialchars($badge) ?>">
                <span class="akd-award-hero__badge-dot"></span>
                <?= htmlspecialchars($copy['badge']) ?>
            </span>
        </div>

        <h1 class="akd-award-hero__headline" id="anaa-hero-heading">
            <?= htmlspecialchars(akd_award_text($copy['headline'], $year)) ?>
        </h1>

        <p class="akd-award-hero__desc"><?= htmlspecialchars(akd_award_text($copy['heroDescription'], $year)) ?></p>

        <?php if (!empty($copy['primary']) || !empty($copy['secondary'])): ?>
            <div class="akd-award-hero__actions">
                <?php if (!empty($copy['primary'])): ?>
                    <a href="<?= htmlspecialchars($copy['primary'][1]) ?>" class="akd-award-btn akd-award-btn--primary">
                        <?= htmlspecialchars($copy['primary'][0]) ?>
                    </a>
                <?php endif; ?>
                <?php if (!empty($copy['secondary'])): ?>
                    <a href="<?= htmlspecialchars($copy['secondary'][1]) ?>" class="akd-award-btn akd-award-btn--ghost">
                        <?= htmlspecialchars($copy['secondary'][0]) ?>
                    </a>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php if ($edition !== null): ?>
            <dl class="akd-award-hero__stats">
                <div class="akd-award-hero__stat">
                    <dt>Season</dt>
                    <dd><?= htmlspecialchars((string) $year) ?></dd>
                </div>
                <?php if (!empty($stats['categories'])): ?>
                    <div class="akd-award-hero__stat">
                        <dt>Categories</dt>
                        <dd><?= htmlspecialchars((string) $stats['categories']) ?></dd>
                    </div>
                <?php endif; ?>
                <?php if ($stats['nominees'] !== null): ?>
                    <div class="akd-award-hero__stat">
                        <dt>Nominees</dt>
                        <dd><?= htmlspecialchars((string) $stats['nominees']) ?></dd>
                    </div>
                <?php endif; ?>
            </dl>
        <?php endif; ?>
    </div>
</section>