<?php
// public/admin/awards/partials/anaa-overview.php
// Expects $overview (array|null) and $loadError (bool) from public/admin/awards/anaa.php.
// Awards windows are in UTC on purpose: UTC is authoritative for the whole awards system.

use App\Security\Nonce;
use App\Services\Awards\DailyWindow;

$h = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$utc = static function (?string $value): string {
    if ($value === null || $value === '') {
        return '';
    }

    try {
        return DailyWindow::parse(str_replace(['T', 'Z'], [' ', ''], $value))->format('j M Y, H:i') . ' UTC';
    } catch (\Throwable) {
        return $value;
    }
};
$day = static function (?string $value): string {
    if ($value === null || $value === '') {
        return '';
    }

    try {
        return DailyWindow::parseDay($value)->format('j M Y');
    } catch (\Throwable) {
        return $value;
    }
};

$phaseLabels = ['coming_soon' => 'Coming soon', 'nominations' => 'Nominations', 'voting' => 'Voting', 'winners' => 'Winners', 'archived' => 'Archived'];
$statusLabels = ['scheduled' => 'Scheduled', 'active' => 'Open', 'awaiting_review' => 'Awaiting review',
    'ready_for_transition' => 'Ready for the next phase', 'published' => 'Published', 'archived' => 'Archived'];
$statusTones = ['active' => 'live', 'awaiting_review' => 'attention', 'ready_for_transition' => 'attention', 'published' => 'done'];
$badge = static fn (string $status): string => '<span class="akd-aw-badge'
    . (isset($statusTones[$status]) ? ' akd-aw-badge--' . $statusTones[$status] : '') . '">'
    . htmlspecialchars($statusLabels[$status] ?? $status, ENT_QUOTES, 'UTF-8') . '</span>';

$protection = $overview['protection'] ?? ['state' => 'unknown'];
$edition = $overview['edition'] ?? null;
$editions = $overview['editions'] ?? [];
$last = $protection['last'] ?? null;
?>

<?php if (!$loadError && ($protection['state'] ?? 'unknown') !== 'protected'): ?>
    <?php
    if ($protection['state'] === 'skipped') {
        $bannerTitle = 'Database protection is switched off';
        $bannerText = 'This deployment skipped the database triggers'
            . ($last && !empty($last['at']) ? ' on ' . $utc((string) $last['at']) : '')
            . ($last && !empty($last['reason']) ? ' (reason given: ' . $last['reason'] . ')' : '')
            . '. Completed editions are protected by the application only.';
    } elseif ($protection['state'] === 'missing') {
        $bannerTitle = 'Database protection is incomplete';
        $bannerText = (int) $protection['missing'] . ' of ' . (int) $protection['expected']
            . ' protection triggers are missing and nothing records why.';
    } else {
        $bannerTitle = 'Database protection could not be checked';
        $bannerText = 'Check the server log. Completed editions may not be protected.';
    }
    ?>
    <div class="akd-aw-banner" role="alert">
        <span class="akd-aw-banner__icon" aria-hidden="true"><i class="fa-solid fa-triangle-exclamation"></i></span>
        <div>
            <div class="akd-aw-banner__title"><?= $h($bannerTitle) ?></div>
            <p class="akd-aw-banner__text">
                <?= $h($bannerText) ?>
                When the host allows it, run <code>php bin/anaa-deploy-check.php --install</code>.
            </p>
        </div>
    </div>
<?php endif; ?>

<?php
$overviewTabs = ['overview' => 'Overview', 'phases' => 'Phases', 'winners' => 'Winners & history', 'picks' => 'Community Picks', 'communications' => 'Communications'];
?>
<div class="akd-aw-setup" id="akdAnaaOverview">
    <div class="akd-aw-tabs" role="tablist" aria-label="Overview sections">
        <?php foreach ($overviewTabs as $key => $label): ?>
            <button type="button" class="akd-aw-tabs__tab" role="tab" id="awTab-<?= $key ?>"
                aria-controls="awPanel-<?= $key ?>" aria-selected="<?= $key === 'overview' ? 'true' : 'false' ?>"
                <?= $key === 'overview' ? '' : 'tabindex="-1"' ?> data-aw-tab="<?= $key ?>"
            ><?= htmlspecialchars($label) ?></button>
        <?php endforeach; ?>
    </div>

    <section class="akd-aw-panel" id="awPanel-overview" role="tabpanel" aria-labelledby="awTab-overview" data-aw-panel="overview">
        <?php if ($loadError): ?>
            <section class="akd-aw-card akd-aw-empty" role="alert">
                <span class="akd-aw-empty__icon" aria-hidden="true"><i class="fa-solid fa-circle-exclamation"></i></span>
                <h2 class="akd-aw-empty__title">Couldn't load the overview</h2>
                <p class="akd-aw-empty__text">Check your connection and try again.</p>
                <a class="akd-admin-btn" href="/admin/awards/anaa"><i class="fa-solid fa-rotate-right" aria-hidden="true"></i> Try again</a>
            </section>
        <?php elseif ($edition === null): ?>
            <section class="akd-aw-card akd-aw-empty">
                <span class="akd-aw-empty__icon" aria-hidden="true"><i class="fa-solid fa-trophy"></i></span>
                <h2 class="akd-aw-empty__title">No active edition</h2>
                <p class="akd-aw-empty__text">Create the first edition to start setting up the awards. Editions are created in Setup.</p>
                <a class="akd-admin-btn akd-admin-btn--primary" href="/admin/awards/anaa/setup">Go to Setup</a>
            </section>
        <?php else: ?>
        <?php $next = $edition['next']; $counts = $edition['counts']; ?>
            <div class="akd-aw-hero">
                <section class="akd-aw-card akd-aw-edition" aria-label="Active edition">
                    <p class="akd-aw-eyebrow">Active edition</p>
                    <div class="akd-aw-edition__year"><?= (int) $edition['year'] ?></div>
                    <div class="akd-aw-edition__row">
                        <span class="akd-aw-edition__meta"><?= $h($phaseLabels[$edition['phase']] ?? $edition['phase']) ?></span>
                        <?= $badge((string) $edition['status']) ?>
                    </div>
                    <?php if (!empty($edition['eligibility']['start']) && !empty($edition['eligibility']['end'])): ?>
                        <p class="akd-aw-edition__meta">
                            Eligible releases: <?= $h($day($edition['eligibility']['start'])) ?> to <?= $h($day($edition['eligibility']['end'])) ?>
                        </p>
                    <?php endif; ?>
                    <?php if ($edition['revision'] !== null): ?>
                        <p class="akd-aw-edition__meta">
                            Results revision <?= (int) $edition['revision']['number'] ?>,
                            <?= $edition['revision']['confirmed'] ? 'confirmed' : 'not confirmed yet' ?>
                        </p>
                    <?php endif; ?>
                </section>

                <section class="akd-aw-card akd-aw-next akd-aw-next--<?= $h($next['tone']) ?>" aria-labelledby="awNextTitle">
                    <p class="akd-aw-eyebrow">Next step</p>
                    <h2 class="akd-aw-card__title" id="awNextTitle"><?= $h($next['title']) ?></h2>
                    <?php if ($next['text'] !== ''): ?><p class="akd-aw-card__text"><?= $h($next['text']) ?></p><?php endif; ?>
                    <?php if (!empty($next['href'])): ?>
                        <a class="akd-admin-btn akd-admin-btn--primary" href="<?= $h($next['href']) ?>"><?= $h($next['label']) ?></a>
                    <?php endif; ?>
                </section>
            </div>

            <div class="akd-aw-grid">
                <section class="akd-aw-card" aria-labelledby="awPeriodsTitle">
                    <div class="akd-aw-card__head"><h2 class="akd-aw-card__title" id="awPeriodsTitle">Periods</h2></div>

                    <?php foreach (['nominations' => 'Nominations', 'voting' => 'Voting'] as $key => $label): ?>
                        <?php
                        $w = $edition['windows'][$key] ?? null;

                        if ($w === null) {
                            $state = 'Not scheduled yet';
                        } elseif ($w['closed_early_at'] !== null) {
                            $state = 'Closed early on ' . $utc((string) $w['closed_early_at']);
                        } elseif ($w['period'] === 'closed') {
                            $state = 'Closed';
                        } elseif ($w['period'] === 'scheduled') {
                            $state = 'Opens ' . $utc((string) $w['opens_at']);
                        } elseif ($w['accepting']) {
                            $state = 'Open, accepting now';
                        } else {
                            $state = 'Open, next daily window ' . $utc((string) $w['next_opens_at']);
                        }
                        ?>
                        <div class="akd-aw-window">
                            <span class="akd-aw-window__name"><?= $h($label) ?></span>
                            <?php if ($w !== null): ?>
                                <span class="akd-aw-window__days"><?= $h($day($w['first_day'])) ?> to <?= $h($day($w['last_day'])) ?></span>
                            <?php endif; ?>
                            <span class="akd-aw-window__state"><?= $h($state) ?></span>
                        </div>
                    <?php endforeach; ?>

                    <p class="akd-aw-note">Each period is open every day from 06:00 to 24:00 UTC. All times here are UTC.</p>
                </section>

                <section class="akd-aw-card" aria-labelledby="awProgressTitle">
                    <div class="akd-aw-card__head"><h2 class="akd-aw-card__title" id="awProgressTitle">Progress</h2></div>
                    <div class="akd-aw-stats">
                        <?php
                        $tiles = [
                            'Categories' => $counts['categories'],
                            'Shortlisted' => $counts['shortlisted'],
                            'Official nominees' => $counts['official_nominees'],
                            'Votes cast' => $counts['votes'],
                            'Runoffs (open / all)' => $counts['open_runoffs'] . ' / ' . $counts['runoffs'],
                            'Winners' => $counts['winners'],
                        ];
                        ?>
                        <?php foreach ($tiles as $label => $value): ?>
                            <div class="akd-aw-stat">
                                <div class="akd-aw-stat__value"><?= $h($value) ?></div>
                                <div class="akd-aw-stat__label"><?= $h($label) ?></div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </section>

                <?php if ($edition['checklist'] !== null): ?>
                    <section class="akd-aw-card" aria-labelledby="awChecklistTitle">
                        <div class="akd-aw-card__head">
                            <h2 class="akd-aw-card__title" id="awChecklistTitle">Before nominations can open</h2>
                        </div>
                        <ul class="akd-aw-checklist">
                            <?php foreach ($edition['checklist']['items'] as $item): ?>
                                <li class="<?= $item['passed'] ? 'is-pass' : 'is-fail' ?>">
                                    <i class="fa-solid <?= $item['passed'] ? 'fa-circle-check' : 'fa-circle-exclamation' ?>" aria-hidden="true"></i>
                                    <span>
                                        <?= $h($item['label']) ?>
                                        <?php if (!empty($item['detail'])): ?><span class="akd-aw-checklist__detail"><?= $h($item['detail']) ?></span><?php endif; ?>
                                    </span>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </section>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php if (!$loadError && $editions !== []): ?>
            <section class="akd-aw-card" aria-labelledby="awHistoryTitle">
                <div class="akd-aw-card__head"><h2 class="akd-aw-card__title" id="awHistoryTitle">Editions</h2></div>
                <ul class="akd-aw-history">
                    <?php foreach ($editions as $item): ?>
                        <li class="akd-aw-history__row">
                            <span class="akd-aw-history__year"><?= (int) $item['year'] ?></span>
                            <span class="akd-aw-history__phase"><?= $h($phaseLabels[$item['phase']] ?? $item['phase']) ?></span>
                            <?= $badge((string) $item['status']) ?>
                            <?php if ($item['active']): ?><span class="akd-aw-pill">Active</span><?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endif; ?>
    </section>

    <?php foreach (['phases', 'winners', 'picks', 'communications'] as $key): ?>
        <section class="akd-aw-panel" id="awPanel-<?= $key ?>" role="tabpanel" aria-labelledby="awTab-<?= $key ?>"
            data-aw-panel="<?= $key ?>" hidden></section>
    <?php endforeach; ?>
</div>

<script type="application/json" id="akdAnaaOverviewData"<?= Nonce::attr() ?>>
    <?= json_encode(
        $overviewBootstrap,
        JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
            | JSON_INVALID_UTF8_SUBSTITUTE
    ) ?>
</script>