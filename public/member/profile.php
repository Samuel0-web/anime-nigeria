<?php
$page_title       = "Profile";
$page_description = "Your personal space on Anime Nigeria.";

$breadcrumbs = [
    ['label' => 'Dashboard', 'url' => '/dashboard'],
    ['label' => 'Profile', 'url' => null],
];

require_once __DIR__ . '/includes/header.php';

// ---- Real data, from $user (already loaded in header.php) ----
$fullname    = $user['fullname'] ?? 'Member';
$username    = $user['username'] ?? 'member';
$email       = $user['email'] ?? '';
$role        = $user['role'] ?? 'member';
$isVerified  = !empty($user['email_verified_at']);
$isGoogle    = ($user['auth_provider'] ?? 'local') === 'google';
$memberSince = !empty($user['created_at']) ? date('M Y', strtotime($user['created_at'])) : '—';
$avatarUrl   = $user['avatar'] ?? null;

$nameParts    = explode(' ', $fullname);
$initial1     = substr($nameParts[0] ?? 'U', 0, 1);
$initial2     = isset($nameParts[1]) ? substr($nameParts[1], 0, 1) : '';
$userInitials = strtoupper($initial1 . $initial2);

// ---- Hardcoded — no backing columns yet, kept as named vars for easy backend swap ----
$level       = 12;
$levelTitle  = 'E Rank';
$xpCurrent   = 3450;
$xpToNext    = 5000;
$xpRemaining = $xpToNext - $xpCurrent;
$xpProgress  = (int) round(($xpCurrent / $xpToNext) * 100);

$rankLabel   = 'Top 5%';
$rankCaption = 'Higher than 95% of members';

// ---- Achievements (AchievementService; same cards as /member/achievements.php) ----
$achievementCards       = [];
$achievementEarnedCount = 0;
$achievementsFailed     = false;
$achievementsOwner      = true;

try {
    $memberId               = (int) $user['id'];
    $achievementCards       = \App\Services\AchievementService::make()->cards($memberId, $memberId);
    // Counted from the SAME cards that are displayed, so total and cards can never disagree.
    $achievementEarnedCount = \App\Support\AchievementPresenter::earnedCount($achievementCards);
} catch (\Throwable $e) {
    \App\Core\Logger::error($e);
    $achievementsFailed = true;
}

$achievementsPreview = array_slice($achievementCards, 0, 8); // 8 newest cards, same order as the full page

$stats = [
    ['label' => 'Votes Cast',       'value' => 128, 'icon' => 'fa-solid fa-check-square', 'trend' => '+12 this month'],
    ['label' => 'Trivia Completed', 'value' => 34,  'icon' => 'fa-solid fa-brain',        'trend' => null],
    ['label' => 'Trivia Wins',      'value' => 21,  'icon' => 'fa-solid fa-crown',        'trend' => null],
    ['label' => 'Badges Earned',    'value' => $achievementEarnedCount,   'icon' => 'fa-solid fa-medal', 'trend' => null],
];

// ---- SECTION 3 — Achievements: data is prepared above ($achievementsPreview) ----

// ---- SECTION 4 — Activity Timeline (hardcoded, except the join date which is real) ----
$activityGroups = [
    'Today' => [
        ['icon' => 'fa-solid fa-crown',         'title' => 'Won Weekly Trivia',            'desc' => 'Placed first in this week\'s trivia challenge.', 'time' => '2 hours ago'],
        ['icon' => 'fa-solid fa-brain',         'title' => 'Completed Naruto Trivia',      'desc' => 'Finished the Naruto-themed trivia set.',          'time' => '5 hours ago'],
        ['icon' => 'fa-solid fa-check-square',  'title' => 'Voted for Best Anime Villain', 'desc' => 'Cast a vote in the Anime Awards.',                'time' => '8 hours ago'],
    ],
    'Yesterday' => [
        ['icon' => 'fa-solid fa-check-square',  'title' => 'Voted for Best Anime Opening', 'desc' => 'Cast a vote in the Anime Awards.',                'time' => 'Yesterday'],
        ['icon' => 'fa-solid fa-medal',         'title' => 'Earned First Badge',           'desc' => 'Unlocked the Founding Member badge.',             'time' => 'Yesterday'],
    ],
    'This Week' => [
        ['icon' => 'fa-solid fa-bolt',          'title' => 'Reached Level 12',             'desc' => 'Leveled up after a strong week of activity.',     'time' => '3 days ago'],
        ['icon' => 'fa-solid fa-check-square',  'title' => 'Finished 25 Votes',            'desc' => 'Cast your 25th vote across all categories.',      'time' => '5 days ago'],
        ['icon' => 'fa-solid fa-comments',      'title' => 'Commented on Community Post',  'desc' => 'Joined a discussion in the community feed.',      'time' => '6 days ago'],
    ],
    'Earlier' => [
        ['icon' => 'fa-solid fa-cake-candles',  'title' => 'Earned Anniversary Badge',     'desc' => 'Celebrated one year with Anime Nigeria.',         'time' => 'Jan 2026'],
        ['icon' => 'fa-solid fa-door-open',     'title' => 'Joined Anime Nigeria',         'desc' => 'Became a member of the community.',               'time' => $memberSince],
    ],
];
?>

<main class="akd-content">
    <div class="akd-profile"
        data-profile-config='<?= htmlspecialchars(json_encode([
            'isGoogle' => $isGoogle,
            'userInitials' => $userInitials,
            'avatarColor' => $avatarColor,
            'avatarUrl' => $avatarUrl ?? '',
            'fullname' => $fullname,
            'username' => $username,
        ], JSON_UNESCAPED_SLASHES), ENT_QUOTES, 'UTF-8') ?>'
    >

        <!-- SECTION 1 — Profile Overview -->
        <section class="akd-profile-hero">
            <div class="akd-profile-hero__identity">
                <div class="akd-avatar-ring" data-user-avatar-container>
                    <?php /* Only the image sits inside the Fancybox anchor; the initials
                        fallback remains a plain sibling so a user with no uploaded
                        avatar has no clickable target. updateUserUI() in
                        profile-modal.js toggles this anchor in/out of view when the
                        avatar changes. */ ?>
                    <a class="akd-avatar-ring__link" data-user-avatar-link
                        href="<?= htmlspecialchars($avatarUrl ?? '') ?>" data-fancybox
                        aria-label="View profile picture"
                        <?= $avatarUrl ? '' : 'data-style="display:none"' ?>
                    >
                        <img data-user-avatar
                            src="<?= htmlspecialchars($avatarUrl ?? '') ?>"
                            alt="<?= htmlspecialchars($fullname) ?>"
                            class="akd-avatar-ring__image"
                            <?= $avatarUrl ? '' : 'data-style="display:none"' ?>
                        >
                    </a>

                    <div data-user-avatar-initials class="akd-avatar-ring__image akd-avatar-ring__image--initials"
                        data-style="<?= $avatarUrl ? 'display:none;' : 'display:flex;' ?>; background-color: <?= htmlspecialchars($avatarColor) ?>;"
                    >
                        <?= htmlspecialchars($userInitials) ?>
                    </div>
                </div>

                <div class="akd-profile-hero__info">
                    <div class="akd-profile-hero__name-row">
                        <h1 data-user-fullname class="akd-profile-hero__name"><?= htmlspecialchars($fullname) ?></h1>
                        <span class="akd-role-badge akd-role-badge--<?= htmlspecialchars($role) ?>"><?= htmlspecialchars($role) ?></span>
                    </div>

                    <span data-user-username class="akd-profile-hero__username">@<?= htmlspecialchars($username) ?></span>

                    <div class="akd-profile-hero__email-row">
                        <i class="fa-solid fa-envelope"></i>
                        <span><?= htmlspecialchars($email) ?></span>
                        <?php if ($isVerified): ?>
                            <i class="fa-solid fa-circle-check akd-verified-icon" aria-label="Verified" title="Verified"></i>
                        <?php endif; ?>
                    </div>

                    <?php $brainValue = $user['xp'] ?? $xpCurrent ?? 0; ?>
                    <div class="akd-brain-badge" title="Brain Cells (BC)">
                        <i class="fa-solid fa-brain" aria-hidden="true"></i>
                        <div class="akd-brain-badge__text">
                            <span class="akd-brain-badge__label">Brain Cells (BC)</span>
                            <span class="akd-brain-badge__value"><?= number_format((int) $brainValue) ?></span>
                        </div>
                    </div>

                    <div class="akd-chip-row">
                        <div class="akd-chip">
                            <i class="fa-solid fa-calendar"></i>
                            <span>Member since <?= htmlspecialchars($memberSince) ?></span>
                        </div>
                        <div class="akd-chip">
                            <?php if ($isGoogle): ?>
                                <svg class="akd-google-icon" viewBox="0 0 18 18" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
                                    <path fill="#4285F4" d="M17.64 9.2c0-.637-.057-1.251-.164-1.84H9v3.481h4.844a4.14 4.14 0 0 1-1.796 2.716v2.259h2.908c1.702-1.567 2.684-3.875 2.684-6.615z"/>
                                    <path fill="#34A853" d="M9 18c2.43 0 4.467-.806 5.956-2.184l-2.908-2.259c-.806.54-1.837.86-3.048.86-2.344 0-4.328-1.584-5.036-3.711H.957v2.332A8.997 8.997 0 0 0 9 18z"/>
                                    <path fill="#FBBC05" d="M3.964 10.706A5.41 5.41 0 0 1 3.682 9c0-.593.102-1.17.282-1.706V4.962H.957A8.996 8.996 0 0 0 0 9c0 1.452.348 2.827.957 4.038l3.007-2.332z"/>
                                    <path fill="#EA4335" d="M9 3.58c1.321 0 2.508.454 3.44 1.345l2.582-2.58C13.463.891 11.426 0 9 0A8.997 8.997 0 0 0 .957 4.962L3.964 7.294C4.672 5.167 6.656 3.58 9 3.58z"/>
                                </svg>
                            <?php else: ?>
                                <i class="fa-solid fa-envelope"></i>
                            <?php endif; ?>
                            <span><?= $isGoogle ? 'Google Account' : 'Email Account' ?></span>
                        </div>
                    </div>
                </div>
            </div>

            <div class="akd-identity-card">
                <div class="akd-identity-card__level">
                    <span class="akd-identity-card__eyebrow">Level</span>
                    <span class="akd-identity-card__level-value"><?= $level ?></span>
                    <span class="akd-identity-card__rank-title"><?= htmlspecialchars($levelTitle) ?></span>
                </div>

                <div class="akd-identity-card__xp">
                    <div class="akd-xp-bar">
                        <div class="akd-xp-bar__fill" data-style="width: <?= $xpProgress ?>%"></div>
                    </div>
                    <div class="akd-identity-card__xp-meta">
                        <span><?= $xpProgress ?>%</span>
                        <span><?= number_format($xpRemaining) ?> XP to next level</span>
                    </div>
                </div>

                <div class="akd-identity-card__actions">
                    <button type="button" class="akd-btn akd-btn--primary"
                        data-modal-open="edit-profile"
                    >
                        Edit Profile
                    </button>
                </div>
            </div>
        </section>

        <!-- SECTION 2 — Statistics -->
        <section class="akd-profile-stats">
            <div class="akd-stat-featured">
                <i class="fa-solid fa-ranking-star akd-stat-featured__icon"></i>
                <div class="akd-stat-featured__body">
                    <span class="akd-stat-featured__label">Current Rank</span>
                    <span class="akd-stat-featured__value"><?= htmlspecialchars($rankLabel) ?></span>
                    <span class="akd-stat-featured__trend"><i class="fa-solid fa-arrow-trend-up"></i> <?= htmlspecialchars($rankCaption) ?></span>
                </div>
            </div>

            <div class="akd-stats-grid">
                <?php foreach ($stats as $stat): ?>
                    <div class="akd-stat-card">
                        <i class="<?= htmlspecialchars($stat['icon']) ?> akd-stat-card__icon" aria-hidden="true"></i>
                        <div class="akd-stat-card__body">
                            <span class="akd-stat-card__value"><?= htmlspecialchars((string) $stat['value']) ?></span>
                            <span class="akd-stat-card__label"><?= htmlspecialchars($stat['label']) ?></span>
                            <?php if ($stat['trend']): ?>
                                <span class="akd-stat-card__trend"><?= htmlspecialchars($stat['trend']) ?></span>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>

        </section>

        <!-- SECTION 3 — Achievements (preview: 8 most recent, full list on /member/achievements) -->
        <section class="akd-achievements">
            <div class="akd-section-heading">
                <div class="akd-section-heading__text">
                    <h2 class="akd-section-heading__title">Achievements</h2>
                    <p class="akd-section-heading__subtitle">A trophy cabinet of everything you've earned so far.</p>
                </div>
                <a href="/member/achievements" class="akd-section-heading__action">View All <i class="fa-solid fa-arrow-right"></i></a>
            </div>

            <?php if ($achievementsPreview === []): ?>
                <?php require __DIR__ . '/includes/partials/achievement-empty.php'; ?>
            <?php else: ?>
                <div class="akd-achievements-grid">
                    <?php foreach ($achievementsPreview as $card): ?>
                        <?php require __DIR__ . '/includes/partials/achievement-card.php'; ?>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

        <!-- Awards Earned -->
        <section class="akd-player-awards">
            <div class="akd-section-heading">
                <div class="akd-section-heading__text">
                    <h2 class="akd-section-heading__title">Awards Earned</h2>
                    <p class="akd-section-heading__subtitle">Recognition from the Anime Nigeria Awards.</p>
                </div>
            </div>

            <?php $awards = $user['awards'] ?? []; ?>

            <?php if (empty($awards)): ?>
                <p class="akd-awards-empty">No awards earned yet.</p>
            <?php else: ?>
                <div class="akd-awards-list">
                    <?php foreach ($awards as $award): ?>
                        <span class="akd-award-chip">
                            <i class="<?= htmlspecialchars($award['icon']) ?>"></i>
                            <?= htmlspecialchars($award['name']) ?>
                        </span>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

        <section class="akd-profile-stats">
            <div class="akd-section-heading">
                <div class="akd-section-heading__text">
                    <h2 class="akd-section-heading__title">Community Statistics</h2>
                </div>
            </div>

            <div class="akd-stats-grid">
                <div class="akd-stat-card">
                    <i class="fa-solid fa-check-square akd-stat-card__icon" aria-hidden="true"></i>
                    <div class="akd-stat-card__body">
                        <span class="akd-stat-card__value"><?= htmlspecialchars((string) ($user['votes_cast'] ?? $stats[0]['value'])) ?></span>
                        <span class="akd-stat-card__label">Votes Cast</span>
                    </div>
                </div>

                <div class="akd-stat-card">
                    <i class="fa-solid fa-comments akd-stat-card__icon" aria-hidden="true"></i>
                    <div class="akd-stat-card__body">
                        <span class="akd-stat-card__value"><?= htmlspecialchars((string) ($user['comments'] ?? 94)) ?></span>
                        <span class="akd-stat-card__label">Comments</span>
                    </div>
                </div>

                <div class="akd-stat-card">
                    <i class="fa-solid fa-images akd-stat-card__icon" aria-hidden="true"></i>
                    <div class="akd-stat-card__body">
                        <span class="akd-stat-card__value"><?= htmlspecialchars((string) ($user['gallery_posts'] ?? 27)) ?></span>
                        <span class="akd-stat-card__label">Gallery Posts</span>
                    </div>
                </div>

                <div class="akd-stat-card">
                    <i class="fa-solid fa-flag-checkered akd-stat-card__icon" aria-hidden="true"></i>
                    <div class="akd-stat-card__body">
                        <span class="akd-stat-card__value"><?= htmlspecialchars((string) ($user['challenges_joined'] ?? 18)) ?></span>
                        <span class="akd-stat-card__label">Challenges Joined</span>
                    </div>
                </div>
            </div>
        </section>

        <section class="akd-profile-stats">
            <div class="akd-section-heading">
                <div class="akd-section-heading__text">
                    <h2 class="akd-section-heading__title">Trivia Statistics</h2>
                </div>
            </div>

            <div class="akd-stats-grid">
                <div class="akd-stat-card">
                    <i class="fa-solid fa-brain akd-stat-card__icon" aria-hidden="true"></i>
                    <div class="akd-stat-card__body">
                        <span class="akd-stat-card__value"><?= htmlspecialchars((string) ($user['trivia_completed'] ?? 34)) ?></span>
                        <span class="akd-stat-card__label">Trivia Completed</span>
                    </div>
                </div>

                <div class="akd-stat-card">
                    <i class="fa-solid fa-crown akd-stat-card__icon" aria-hidden="true"></i>
                    <div class="akd-stat-card__body">
                        <span class="akd-stat-card__value"><?= htmlspecialchars((string) ($user['trivia_wins'] ?? 21)) ?></span>
                        <span class="akd-stat-card__label">Trivia Wins</span>
                    </div>
                </div>

                <div class="akd-stat-card">
                    <i class="fa-solid fa-percent akd-stat-card__icon" aria-hidden="true"></i>
                    <div class="akd-stat-card__body">
                        <span class="akd-stat-card__value"><?= htmlspecialchars((string) ($user['win_rate_percent'] ?? 92)) ?>%</span>
                        <span class="akd-stat-card__label">Win Rate</span>
                    </div>
                </div>
            </div>
        </section>

        <!-- SECTION 4 — Activity Timeline -->
        <section class="akd-timeline akd-timeline--spaced">
            <div class="akd-section-heading">
                <div class="akd-section-heading__text">
                    <h2 class="akd-section-heading__title">Activity Timeline</h2>
                    <p class="akd-section-heading__subtitle">Your journey with Anime Nigeria so far.</p>
                </div>
            </div>

            <div class="akd-timeline__track">
                <?php foreach ($activityGroups as $groupLabel => $items): ?>
                    <div class="akd-timeline__group">
                        <h3 class="akd-timeline__group-label"><?= htmlspecialchars($groupLabel) ?></h3>
                        <ul class="akd-timeline__list">
                            <?php foreach ($items as $item): ?>
                                <li class="akd-timeline__item">
                                    <span class="akd-timeline__node"><i class="<?= htmlspecialchars($item['icon']) ?>"></i></span>
                                    <div class="akd-timeline__card">
                                        <span class="akd-timeline__title"><?= htmlspecialchars($item['title']) ?></span>
                                        <span class="akd-timeline__desc"><?= htmlspecialchars($item['desc']) ?></span>
                                        <span class="akd-timeline__time"><?= htmlspecialchars($item['time']) ?></span>
                                    </div>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>
    </div>
</main>

<?php require_once __DIR__ . '/includes/footer.php'; ?>