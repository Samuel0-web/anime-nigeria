<?php
/**
 * @var array{id:string,type:string,category:string,accent:string,icon:string,title:string,description:string,time:string,ts:int,unread:bool,cta?:array} $item
 *
 * cta.url is validated when the notification is created (relative path or http/https
 * only) and escaped here.
 */
$hasCta   = !empty($item['cta']['label']) && !empty($item['cta']['url']);
$isUnread = !empty($item['unread']);
?>
<li class="akd-anotif-row<?= $isUnread ? ' akd-anotif-row--unread' : '' ?>" role="listitem"
    data-notify-row="<?= htmlspecialchars($item['type']) ?>"
    data-notify-id="<?= htmlspecialchars($item['id']) ?>"
    data-notify-unread="<?= $isUnread ? '1' : '0' ?>"
>
    <label class="akd-ann-check">
        <input type="checkbox" data-notify-select aria-label="Select <?= htmlspecialchars($item['title']) ?>">
        <span class="akd-ann-check__box" aria-hidden="true">
            <i class="fa-solid fa-check"></i><i class="fa-solid fa-minus"></i>
        </span>
    </label>

    <span class="akd-anotif-icon akd-anotif-icon--<?= htmlspecialchars($item['accent']) ?>" aria-hidden="true">
        <i class="fa-solid <?= htmlspecialchars($item['icon']) ?>"></i>
    </span>

    <div class="akd-anotif-row__body">
        <div class="akd-anotif-row__top">
            <?php if ($isUnread): ?>
                <span class="akd-anotif-row__dot" aria-hidden="true"></span>
                <span class="visually-hidden">New</span>
            <?php endif; ?>
            <span class="akd-anotif-row__category"><?= htmlspecialchars($item['category']) ?></span>
            <span class="akd-anotif-row__time" data-ts="<?= (int) ($item['ts'] ?? 0) ?>"><?= htmlspecialchars($item['time']) ?></span>
        </div>

        <h3 class="akd-anotif-row__title"><?= htmlspecialchars($item['title']) ?></h3>

        <?php if (!empty($item['description'])): ?>
            <p class="akd-anotif-row__text"><?= htmlspecialchars($item['description']) ?></p>
        <?php endif; ?>

        <?php if ($hasCta): ?>
            <a href="<?= htmlspecialchars($item['cta']['url']) ?>" class="akd-anotif-row__cta">
                <?= htmlspecialchars($item['cta']['label']) ?>
                <i class="fa-solid fa-arrow-right" aria-hidden="true"></i>
            </a>
        <?php endif; ?>
    </div>

    <div class="akd-anotif-row__actions">
        <button type="button" class="akd-ann-iconbtn akd-ann-iconbtn--danger" data-notify-delete
            aria-label="Delete this notification" title="Delete"
        >
            <i class="fa-regular fa-trash-can" aria-hidden="true"></i>
        </button>
    </div>
</li>