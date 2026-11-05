<?php
/**
 * Hardcoded mock data for the member dashboard.
 * Structure mirrors what a service/repository would return later —
 * swap each array for real data without touching the partials.
 */
// ---- Achievements: AchievementService, same cards as the Achievements page ---
// Rows are one per card (a group never repeats) and the total counts individual awards,
// both derived from the same cards. On any failure the card shows its empty state and the
// total stays 0 (the error is logged).
$achievementRows        = [];
$achievementEarnedCount = 0;

try {
    $memberId = (int) $auth->id();
    $achievementCards       = \App\Services\AchievementService::make()->cards($memberId, $memberId);
    $achievementRows        = \App\Support\AchievementPresenter::dashboardRows($achievementCards, 3);
    $achievementEarnedCount = \App\Support\AchievementPresenter::earnedCount($achievementCards);
} catch (\Throwable $e) {
    \App\Core\Logger::error($e);
}

$dashboardData = [
    'welcome' => [
        'name'    => 'Emmanuel',
        'message' => "Here's what's happening around Anime Nigeria.",
    ],

    'events' => [
        [
            'id'          => 'trivia-night',
            'status'      => 'live',
            'statusLabel' => 'LIVE',
            'title'       => 'Anime Trivia Night',
            'meta'        => '12:43 remaining',
            'action'      => 'Join Trivia',
            'url'         => '/member/trivia',
            'image'       => '/uploads/frieren-poster.webp',
        ],
        [
            'id'          => 'voice-challenge',
            'status'      => 'starts-soon',
            'statusLabel' => 'STARTS SOON',
            'title'       => 'Anime Voice Challenge',
            'meta'        => 'Starts in 1h 24m',
            'action'      => 'View Challenge',
            'url'         => '/member/challenges',
            'image'       => '/uploads/logos/upscalemedia-transformed (1).png',
        ],
        [
            'id'          => 'community-awards',
            'status'      => 'upcoming',
            'statusLabel' => 'UPCOMING',
            'title'       => 'Community Awards 2026',
            'meta'        => 'Nominations open tomorrow',
            'action'      => 'View Awards',
            'url'         => '/member/awards',
            'image'       => '/uploads/upscalemedia-transformed (2).png',
        ],
        [
            'id'          => 'seasonal-trivia',
            'status'      => 'upcoming',
            'statusLabel' => 'UPCOMING',
            'title'       => 'Seasonal Trivia: Summer Arc',
            'meta'        => 'Opens this weekend',
            'action'      => 'View Trivia',
            'url'         => '/member/trivia',
            'image'       => '/uploads/upscalemedia-transformed (3).png',
        ],
    ],

    'notifications' => [], // filled from the database below

    'progress' => [
        ['label' => 'Challenges Joined', 'value' => 14, 'icon' => 'fa-flag-checkered'],
        ['label' => 'Trivia Played',     'value' => 27, 'icon' => 'fa-brain'],
        ['label' => 'Achievements',      'value' => $achievementEarnedCount,  'icon' => 'fa-medal'],
        ['label' => 'Awards Received',   'value' => 2,  'icon' => 'fa-trophy'],
    ],

    'achievements' => $achievementRows, // artwork/name/text/time, derived above

    'announcements' => [], // filled from the database below

    'majorEvent' => [
        'title'  => 'Community Awards 2026',
        'text'   => 'Nomination season is almost here.',
        'action' => 'View Awards',
        'url'    => '/member/awards',
        'image'  => '/uploads/upscalemedia-transformed (2).png',
    ],

    'quickActions' => [
        ['icon' => 'fa-user',            'label' => 'Profile',       'text' => 'View and edit your profile',        'url' => '/member/profile'],
        ['icon' => 'fa-medal',           'label' => 'Achievements',  'text' => "See everything you've unlocked",    'url' => '/member/achievements'],
        ['icon' => 'fa-circle-question', 'label' => 'Help Centre',   'text' => 'Guides, FAQs and support',          'url' => '/member/help'],
    ],

];

// ---- Announcements preview ---------------------------------------------------
// Same source of truth and cache as /member/announcements: the newest three
// announcements, adapted to the title/text/date shape the dashboard partial
// renders. On any failure the card simply shows its empty state.
try {
    $dashboardData['announcements'] = array_map(
        static function (array $item): array {
            $timestamp = strtotime($item['date']);

            return [
                'title' => $item['title'],
                'text'  => $item['excerpt'],
                'date'  => date(date('Y', $timestamp) === date('Y') ? 'M j' : 'M j, Y', $timestamp),
            ];
        },
        \App\Services\AnnouncementService::make()->memberBatch(null, null, 4)['items']
    );
} catch (\Throwable $e) {
    \App\Core\Logger::error($e);
}

// ---- Notifications preview ---------------------------------------------------
// The member's own latest notifications, adapted to the icon/accent/title/text/
// time/unread shape the dashboard partial renders. It asks for 4 and keeps 3 so it
// shares the header dropdown's cached read (one cache entry, not two). The
// dashboard never receives live notification objects; it is only ever as fresh
// as the page load. On any failure the card shows its empty state.
try {
    $dashboardData['notifications'] = array_map(
        static fn (array $item): array => [
            'icon'   => $item['icon'],
            'accent' => $item['accent'],
            'title'  => $item['title'],
            'text'   => $item['description'],
            'time'   => $item['time'],
            'unread' => $item['unread'],
        ],
        array_slice(\App\Services\NotificationService::make()->recent((int) $auth->id(), 4), 0, 3)
    );
} catch (\Throwable $e) {
    \App\Core\Logger::error($e);
}