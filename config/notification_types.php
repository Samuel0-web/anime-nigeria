<?php
/**
 * Central notification type registry.
 *
 * audience: which UI shows the type ('member' or 'admin').
 * roles:    users.role values allowed to RECEIVE this type. send() and
 *           sendToRole() both enforce it, so a moderator can never get a
 *           type that lists only 'admin'.
 * icon/accent are defaults; callers may override them per notification.
 * Accents must be one of: gold, teal, violet, ember, crimson.
 * mandatory (optional key): a mandatory type ignores the recipient's in-app notification
 *           preference. Any future security-related type MUST set it.
 *
 * Admin types only describe what the architecture supports. A producer
 * is added when the matching feature actually exists.
 */
return [
    // ---- Member ----------------------------------------------------------
    'achievement'     => ['label' => 'Achievements',     'audience' => 'member', 'icon' => 'fa-medal',            'accent' => 'ember',   'roles' => ['member']],
    'quiz'            => ['label' => 'Quizzes',          'audience' => 'member', 'icon' => 'fa-brain',            'accent' => 'teal',    'roles' => ['member']],
    'community_award' => ['label' => 'Community Awards', 'audience' => 'member', 'icon' => 'fa-award',            'accent' => 'gold',    'roles' => ['member']],
    'announcement'    => ['label' => 'Announcements',    'audience' => 'member', 'icon' => 'fa-bullhorn',         'accent' => 'crimson', 'roles' => ['member']],
    'challenge'       => ['label' => 'Challenges',       'audience' => 'member', 'icon' => 'fa-flag-checkered',   'accent' => 'violet',  'roles' => ['member']],
    'anime_award'     => ['label' => 'Anime Awards',     'audience' => 'member', 'icon' => 'fa-star',             'accent' => 'gold',    'roles' => ['member']],

    // ---- Admin / moderator ----------------------------------------------
    'blog'            => ['label' => 'Blog',             'audience' => 'admin',  'icon' => 'fa-blog',             'accent' => 'teal',    'roles' => ['admin', 'moderator']],
    'nomination'      => ['label' => 'Awards',           'audience' => 'admin',  'icon' => 'fa-trophy',           'accent' => 'gold',    'roles' => ['admin', 'moderator']],
    'publishing'      => ['label' => 'Publishing',       'audience' => 'admin',  'icon' => 'fa-calendar-check',   'accent' => 'violet',  'roles' => ['admin', 'moderator']],
    'bug_report'      => ['label' => 'Bug Reports',      'audience' => 'admin',  'icon' => 'fa-bug',              'accent' => 'ember',   'roles' => ['admin']],
    'system'          => ['label' => 'System',           'audience' => 'admin',  'icon' => 'fa-triangle-exclamation', 'accent' => 'crimson', 'roles' => ['admin'], 'mandatory' => true],
];