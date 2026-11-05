<?php
/**
 * One achievement card (Achievements page, Profile preview, player pages).
 *
  * @var array $card One normalized card from AchievementService::cards().
 *
 * Every card carries its slides as a server-rendered <template>; achievements.js clones it into
 * the modal. That keeps ONE artwork renderer and avoids JSON or innerHTML.
 */

$isGroup = ($card['kind'] ?? 'single') === 'group';
?>
<button
    type="button"
    class="akd-achievement-card<?= $isGroup ? ' akd-achievement-card--group' : '' ?>"
    data-achievement-key="<?= htmlspecialchars($card['key']) ?>"
    aria-haspopup="dialog"
>
    <?php if (!empty($card['is_new'])): ?>
        <span class="akd-achievement-card__new">New</span>
    <?php endif; ?>
    <?php if ($isGroup): ?>
        <span class="akd-achievement-card__count">
            <span aria-hidden="true"><?= (int) $card['count'] ?></span>
            <span class="akd-visually-hidden"><?= (int) $card['count'] ?> achievements</span>
        </span>
    <?php endif; ?>
    <span class="akd-achievement-card__icon-wrap"><?php $artwork = $card['artwork']; require __DIR__ . '/achievement-artwork.php'; ?></span>
    <span class="akd-achievement-card__name"><?= htmlspecialchars($card['name']) ?></span>
    <span class="akd-achievement-card__desc"><?= htmlspecialchars($card['desc']) ?></span>
    <span class="akd-achievement-card__date"><?= htmlspecialchars($card['earned_line']) ?></span>

    <template data-achievement-slides>
        <?php foreach ($card['items'] as $item): ?>
            <article class="akd-achievement-slide" data-achievement-slide>
                <div class="akd-achievement-slide__head" data-slide-head>
                    <span class="akd-achievement-modal__art"><?php $artwork = $item['artwork']; require __DIR__ . '/achievement-artwork.php'; ?></span>
                    <h3 class="akd-achievement-modal__name"><?= htmlspecialchars($item['name']) ?></h3>
                    <p class="akd-achievement-modal__desc"><?= htmlspecialchars($item['desc']) ?></p>
                    <div class="akd-achievement-modal__meta">
                        <span class="akd-achievement-modal__date"><?= htmlspecialchars($item['earned_line']) ?></span>
                        <?php if ($item['is_new']): ?>
                            <span class="akd-achievement-modal__new">New</span>
                        <?php endif; ?>
                    </div>
                </div>
                <?php if ($item['story'] !== ''): ?>
                    <p class="akd-achievement-modal__story" data-slide-story><?= htmlspecialchars($item['story']) ?></p>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>
    </template>
</button>