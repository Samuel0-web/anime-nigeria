<?php
/**
 * Expects $awards (public/member/includes/data/awards-view.php) from the parent view. Not shown without categories.
 */

$categories = $awards['categories'];

if ($categories === []) {
    return;
}

$year = $awards['edition']['year'] ?? null;
?>
<section class="akd-award-section" aria-labelledby="anaa-categories-preview-heading">
    <header class="akd-award-section__header">
        <div class="akd-award-section__heading-group">
            <p class="akd-award-section__eyebrow">The Categories</p>
            <h2 class="akd-award-section__title" id="anaa-categories-preview-heading">ANAA <?= htmlspecialchars((string) $year) ?> categories</h2>
            <p class="akd-award-section__desc">A look at every category the community decides this season.</p>
        </div>
    </header>

    <div class="akd-award-categories akd-award-categories--compact">
        <?php foreach ($categories as $category): ?>
            <div class="akd-award-category akd-award-category--<?= htmlspecialchars($category['accent']) ?> akd-award-category--disabled">
                <?php if (!empty($category['image'])): ?>
                    <img src="<?= htmlspecialchars($category['image']) ?>" alt="" class="akd-award-category__img" aria-hidden="true">
                <?php endif; ?>
                <span class="akd-award-category__gradient" aria-hidden="true"></span>
                <span class="akd-award-category__body">
                    <?php if ($category['count'] !== null): ?>
                        <span class="akd-award-category__count"><?= htmlspecialchars(akd_award_plural((int) $category['count'], 'nominee')) ?></span>
                    <?php endif; ?>
                    <span class="akd-award-category__name"><?= htmlspecialchars($category['name']) ?></span>
                </span>
            </div>
        <?php endforeach; ?>
    </div>
</section>