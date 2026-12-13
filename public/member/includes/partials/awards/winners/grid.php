<?php
/**
 * The other category winners. Expects $awards and $others (categories with a winner, minus the featured one)
 * from winners.php. Not shown without any.
 *
 * @var array<string, mixed> $awards
 * @var list<array<string, mixed>> $others
 */

if ($others === []) {
    return;
}

$year = $awards['edition']['year'] ?? null;
?>
<section class="akd-award-section" aria-labelledby="anaa-winners-grid-heading">
    <header class="akd-award-section__header">
        <div class="akd-award-section__heading-group">
            <p class="akd-award-section__eyebrow">Award Results</p>
            <h2 class="akd-award-section__title" id="anaa-winners-grid-heading"><?= htmlspecialchars((string) $year) ?> Winners</h2>
            <p class="akd-award-section__desc">A look at the anime, characters and moments the community chose this year.</p>
        </div>
    </header>

    <div class="akd-award-categories">
        <?php foreach ($others as $category): ?>
            <?php $winner = $category['winner']; ?>
            <div class="akd-award-category akd-award-category--<?= htmlspecialchars($category['accent']) ?>">
                <?php if (!empty($winner['image'])): ?>
                    <img src="<?= htmlspecialchars($winner['image']) ?>" alt="" class="akd-award-category__img" aria-hidden="true">
                <?php endif; ?>
                <span class="akd-award-category__gradient" aria-hidden="true"></span>

                <span class="akd-award-category__body">
                    <span class="akd-winner-tag">
                        <i class="fa-solid fa-star" aria-hidden="true"></i> Winner
                    </span>
                    <span class="akd-award-category__count"><?= htmlspecialchars($category['name']) ?></span>
                    <span class="akd-award-category__name"><?= htmlspecialchars($winner['title']) ?></span>
                    <?php if ($winner['subtitle'] !== ''): ?>
                        <span class="akd-award-category__blurb"><?= htmlspecialchars($winner['subtitle']) ?></span>
                    <?php endif; ?>
                </span>
            </div>
        <?php endforeach; ?>
    </div>
</section>