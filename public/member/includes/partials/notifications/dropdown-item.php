<?php
/** @var array $notif  one item from NotificationService::recent() */
$hasCta = !empty($notif['cta']['url']);
?>
<li class="akd-notif-dropdown__item<?= !empty($notif['unread']) ? ' akd-notif-dropdown__item--unread' : '' ?>"
    data-notif-id="<?= htmlspecialchars($notif['id']) ?>"
>
    <?php if ($hasCta): ?>
        <a href="<?= htmlspecialchars($notif['cta']['url']) ?>" class="akd-notif-dropdown__item-inner akd-notif-dropdown__item-inner--link">
    <?php else: ?>
        <div class="akd-notif-dropdown__item-inner">
    <?php endif; ?>
        <span class="akd-notif-dropdown__icon akd-notif-dropdown__icon--<?= htmlspecialchars($notif['accent']) ?>">
            <i class="fa-solid <?= htmlspecialchars($notif['icon']) ?>" aria-hidden="true"></i>
        </span>
        <span class="akd-notif-dropdown__body">
            <span class="akd-notif-dropdown__item-title">
                <?= htmlspecialchars($notif['title']) ?>
                <?php if (!empty($notif['unread'])): ?>
                    <span class="akd-visually-hidden">, new</span>
                <?php endif; ?>
            </span>
            <?php if (!empty($notif['description'])): ?>
                <span class="akd-notif-dropdown__item-text"><?= htmlspecialchars($notif['description']) ?></span>
            <?php endif; ?>
        </span>
        <span class="akd-notif-dropdown__time"><?= htmlspecialchars($notif['time']) ?></span>
    <?php if ($hasCta): ?>
        </a>
    <?php else: ?>
        </div>
    <?php endif; ?>
</li>