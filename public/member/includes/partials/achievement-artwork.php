<?php
/**
 * Shared achievement artwork renderer (icon | svg | image).
 *
 * @var array $artwork Normalized artwork from AchievementPresenter::artwork().
 *
 * Prints ONLY the artwork element. The caller owns the circular wrapper (size, colours), so
 * the card, modal, dashboard row and any future consumer keep their own look. Decorative: the
 * achievement name is always rendered beside it, so alt is empty. A runtime image failure is
 * swapped for the fallback icon by achievements.js.
 */
if (!is_array($artwork ?? null) || !isset($artwork['type'])) {
    $artwork = \App\Support\AchievementPresenter::fallbackArtwork();
}

$artworkIsImage = in_array($artwork['type'], ['svg', 'image'], true) && !empty($artwork['url']);
?>
<?php if ($artworkIsImage): ?>
<img class="akd-artwork akd-artwork--img" src="<?= htmlspecialchars((string) $artwork['url']) ?>" 
    alt="" loading="lazy" decoding="async" draggable="false" data-achievement-artwork>
<?php else: ?>
<i class="<?= htmlspecialchars((string) $artwork['value']) ?> akd-artwork akd-artwork--icon" aria-hidden="true"></i>
<?php endif; ?>