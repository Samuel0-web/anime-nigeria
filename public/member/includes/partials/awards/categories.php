<?php
/** @var array<string, mixed> $awards */
/**
 * Expects $awards (public/member/includes/data/awards-view.php) from the parent view. Not shown without categories.
 */

$categories = $awards['categories'];

if ($categories === []) {
    return;
}

$copy       = $awards['copy'];
$year       = $awards['edition']['year'] ?? null;
$actionable = !empty($copy['categoryLink']);
?>
<section class="akd-award-section" aria-labelledby="anaa-categories-heading">
    <header class="akd-award-section__header">
        <div class="akd-award-section__heading-group">
            <p class="akd-award-section__eyebrow">Featured Categories</p>
            <h2 class="akd-award-section__title" id="anaa-categories-heading">The <?= htmlspecialchars((string) $year) ?> ANAA</h2>
            <p class="akd-award-section__desc">Explore the categories and discover this year's community picks.</p>
        </div>
    </header>

    <div class="akd-award-categories">
        <?php foreach ($categories as $category): ?>
            <a
                <?php if ($actionable): ?>
                    href="<?= htmlspecialchars($copy['categoryLink']) ?>"
                <?php else: ?>
                    aria-disabled="true"
                    tabindex="-1"
                <?php endif; ?>
                class="akd-award-category akd-award-category--<?= htmlspecialchars($category['accent']) ?><?= !empty($category['featured']) ? ' akd-award-category--featured' : '' ?><?= $actionable ? '' : ' akd-award-category--disabled' ?>"
            >
                <?php if (!empty($category['image'])): ?>
                    <img src="<?= htmlspecialchars($category['image']) ?>" alt="" class="akd-award-category__img" aria-hidden="true">
                <?php endif; ?>

                <span class="akd-award-category__gradient" aria-hidden="true"></span>

                <span class="akd-award-category__body">
                    <?php if ($category['count'] !== null): ?>
                        <span class="akd-award-category__count">
                            <?= htmlspecialchars(akd_award_plural((int) $category['count'], 'nominee')) ?>
                        </span>
                    <?php endif; ?>

                    <span class="akd-award-category__name"><?= htmlspecialchars($category['name']) ?></span>

                    <?php if ($category['blurb'] !== ''): ?>
                        <span class="akd-award-category__blurb"><?= htmlspecialchars($category['blurb']) ?></span>
                    <?php endif; ?>

                    <?php if ($copy['categoryCtaLabel'] !== ''): ?>
                        <span class="akd-award-category__link">
                            <?= htmlspecialchars($copy['categoryCtaLabel']) ?>
                            <?php if ($actionable): ?>
                                <i class="fa-solid fa-arrow-right" aria-hidden="true"></i>
                            <?php endif; ?>
                        </span>
                    <?php endif; ?>
                </span>
            </a>
        <?php endforeach; ?>
    </div>
</section>