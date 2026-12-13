<?php
/**
 * Every nominee of one archived edition, one expandable row per category. Expects $archiveEdition (a history
 * item from MemberAwardsService). Native <details>, so it works without JavaScript. Nominees are in the saved
 * order with the winner first and marked. No position numbers and no vote counts.
 *
 * @var array<string, mixed> $archiveEdition
 */

$nomineeYear = (int) ($archiveEdition['year'] ?? 0);
$nomineeCategories = $archiveEdition['categories'] ?? [];

if ($nomineeCategories === []) {
    return;
}
?>
<div class="akd-award-nominees" role="group" aria-labelledby="anaa-<?= $nomineeYear ?>-nominees-heading">
    <h3 class="akd-award-nominees__title" id="anaa-<?= $nomineeYear ?>-nominees-heading">All nominees</h3>

    <?php foreach ($nomineeCategories as $category): ?>
        <?php $nomineeCount = count($category['nominees']); ?>
        <details class="akd-award-nominees__category">
            <summary class="akd-award-nominees__summary">
                <span class="akd-award-nominees__name"><?= htmlspecialchars($category['name']) ?></span>
                <span class="akd-award-nominees__count"><?= $nomineeCount ?> <?= $nomineeCount === 1 ? 'nominee' : 'nominees' ?></span>
                <i class="fa-solid fa-chevron-down akd-award-nominees__chevron" aria-hidden="true"></i>
            </summary>

            <ul class="akd-award-nominees__items">
                <?php foreach ($category['nominees'] as $nominee): ?>
                    <li class="akd-award-nominees__item<?= $nominee['winner'] ? ' akd-award-nominees__item--winner' : '' ?>">
                        <?php if (!empty($nominee['image'])): ?>
                            <img src="<?= htmlspecialchars($nominee['image']) ?>" alt="" class="akd-award-nominees__thumb" loading="lazy">
                        <?php else: ?>
                            <span class="akd-award-nominees__thumb akd-award-nominees__thumb--empty" aria-hidden="true"></span>
                        <?php endif; ?>

                        <span class="akd-award-nominees__text">
                            <span class="akd-award-nominees__nominee"><?= htmlspecialchars($nominee['title']) ?></span>
                            <?php if ($nominee['subtitle'] !== ''): ?>
                                <span class="akd-award-nominees__sub"><?= htmlspecialchars($nominee['subtitle']) ?></span>
                            <?php endif; ?>
                        </span>

                        <?php if ($nominee['winner']): ?>
                            <span class="akd-winner-tag">
                                <i class="fa-solid fa-star" aria-hidden="true"></i> Winner
                            </span>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        </details>
    <?php endforeach; ?>
</div>