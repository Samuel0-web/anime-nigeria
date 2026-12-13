<?php
/**
 * The featured winner. Expects $featured (a category with a winner) from winners.php. Not shown without one.
 */

if ($featured === null) {
    return;
}

$winner = $featured['winner'];
?>
<section class="akd-winner-feature" aria-labelledby="anaa-featured-winner-heading">
    <?php if (!empty($winner['image'])): ?>
        <img src="<?= htmlspecialchars($winner['image']) ?>" alt="" class="akd-winner-feature__img">
    <?php endif; ?>
    <span class="akd-winner-feature__gradient" aria-hidden="true"></span>
    <span class="akd-winner-feature__grain" aria-hidden="true"></span>

    <div class="akd-winner-feature__content">
        <span class="akd-winner-tag akd-winner-tag--lg">
            <i class="fa-solid fa-star" aria-hidden="true"></i> Winner
        </span>
        <p class="akd-winner-feature__category"><?= htmlspecialchars($featured['name']) ?></p>
        <h2 class="akd-winner-feature__name" id="anaa-featured-winner-heading">
            <?= htmlspecialchars($winner['title']) ?>
        </h2>
        <?php if ($winner['subtitle'] !== ''): ?>
            <p class="akd-winner-feature__note"><?= htmlspecialchars($winner['subtitle']) ?></p>
        <?php endif; ?>
    </div>
</section>