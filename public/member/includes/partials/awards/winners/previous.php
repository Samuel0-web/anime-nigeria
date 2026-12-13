<?php
/** @var array<string, mixed> $awards */
/**
 * Every earlier edition with published winners, newest first. Expects $awards from the parent view. Not shown
 * until an edition has published winners.
 */

$history = $awards['history'];

if ($history === []) {
    return;
}
?>
<?php foreach ($history as $edition): ?>
    <section class="akd-award-section akd-award-section--winners" aria-labelledby="anaa-<?= (int) $edition['year'] ?>-winners-heading">
        <header class="akd-award-section__header">
            <div class="akd-award-section__heading-group">
                <p class="akd-award-section__eyebrow">Award History</p>
                <h2 class="akd-award-section__title" id="anaa-<?= (int) $edition['year'] ?>-winners-heading">ANAA <?= (int) $edition['year'] ?></h2>
            </div>
        </header>

        <div class="akd-award-winners">
            <?php foreach ($edition['winners'] as $winner): ?>
                <div class="akd-award-winner akd-award-winner--<?= htmlspecialchars($winner['accent']) ?>">
                    <?php if (!empty($winner['image'])): ?>
                        <img src="<?= htmlspecialchars($winner['image']) ?>" alt="" class="akd-award-winner__img" aria-hidden="true">
                    <?php endif; ?>
                    <span class="akd-award-winner__gradient" aria-hidden="true"></span>
                    <i class="fa-solid fa-trophy akd-award-winner__icon" aria-hidden="true"></i>
                    <span class="akd-award-winner__category"><?= htmlspecialchars($winner['category']) ?></span>
                    <span class="akd-award-winner__title"><?= htmlspecialchars($winner['subtitle'] !== '' ? $winner['title'] . ', ' . $winner['subtitle'] : $winner['title']) ?></span>
                </div>
            <?php endforeach; ?>
        </div>

        <?php
        // This edition's own Winners card, from its own archived snapshot and year.
        $cardYear = (int) $edition['year'];
        $cardWinners = $edition['winners'] === [] ? null : [
            'mode' => 'winners',
            'year' => $cardYear,
            'logo' => '/uploads/logos/Group-2.png',
            'items' => array_map(static fn (array $winner): array => [
                'category' => $winner['category'], 'title' => $winner['title'],
                'subtitle' => $winner['subtitle'], 'image' => $winner['image'],
            ], $edition['winners']),
        ];
        require __DIR__ . '/card.php';
        ?>

        <?php $archiveEdition = $edition; ?>
        <?php require __DIR__ . '/archive-nominees.php'; ?>
    </section>
<?php endforeach; ?>