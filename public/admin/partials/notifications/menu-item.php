<?php
/** @var array $notif  one item from NotificationService::recent() */
$tag = !empty($notif['cta']['url']) ? 'a' : 'div';
$unread = !empty($notif['unread']);
?>
<li>
    <<?= $tag ?>
        class="akd-admin-menu__notif<?= $unread ? ' akd-admin-menu__notif--unread' : '' ?>"
        data-notif-id="<?= htmlspecialchars($notif['id']) ?>"
        <?= $tag === 'a' ? 'href="' . htmlspecialchars($notif['cta']['url']) . '"' : '' ?>
    >
        <span class="akd-admin-menu__notif-icon akd-admin-menu__notif-icon--<?= htmlspecialchars($notif['accent']) ?>" aria-hidden="true">
            <i class="fa-solid <?= htmlspecialchars($notif['icon']) ?>"></i>
        </span>
        <span class="akd-admin-menu__notif-body">
            <span class="akd-admin-menu__notif-title">
                <?= htmlspecialchars($notif['title']) ?>
                <?php if ($unread): ?><span class="visually-hidden">, new</span><?php endif; ?>
            </span>
            <?php if (!empty($notif['description'])): ?>
                <span class="akd-admin-menu__notif-desc"><?= htmlspecialchars($notif['description']) ?></span>
            <?php endif; ?>
        </span>
        <span class="akd-admin-menu__notif-time"><?= htmlspecialchars($notif['time']) ?></span>
    </<?= $tag ?>>
</li>