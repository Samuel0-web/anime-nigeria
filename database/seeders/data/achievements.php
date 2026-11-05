<?php
/**
 * The achievement CATALOGUE: groups and definitions only. Installed by
 * database/seeders/install-achievements.php. Nothing here is, or creates, an award.
 *
 * Identity is the key (slug / group_key): never rename one once it is installed. Every other
 * field is catalogue-owned and is updated in the database whenever you re-run the seeder.
 * Artwork: ['type' => 'icon', 'value' => 'fa-solid fa-star'] | ['type' => 'svg', 'value' => 'x.svg']
 * | ['type' => 'image', 'value' => 'x.webp'] (files live in public/uploads/artwork/).
 *
 * `rule` is read by App\Support\AchievementRules (the installer ignores it). It is the ONE place the
 * thresholds live: change a number here and the hooks, the backfill and the verify scripts follow.
 *   comment_count     : the member has at least `threshold` persisted comments.
 *   founding_window   : the account was created within `days` days after the earliest real account.
 */

/** Length of the Founding Member window, in days. Defined once, referenced below. */
$foundingDays = 60;

$svg = static fn (string $file): array => ['type' => 'svg', 'value' => $file];

return [
    'groups' => [
        'founding-member' => [
            'name'        => 'Founding Member',
            'description' => 'Reserved for the people who joined Anime Nigeria at the very start.',
            'artwork'     => $svg('ach-founding-member.svg'),
        ],
        'community-contributor' => [
            'name'        => 'Community Contributor',
            'description' => 'Milestones for taking part in the conversation.',
            'artwork'     => $svg('ach-community-contributor.svg'),
        ],
    ],

    'definitions' => [
        'founding-member' => [
            'name' => 'Founding Member',
            'description' => "Joined Anime Nigeria within its first {$foundingDays} days.",
            'story' => 'You were here at the very beginning, before the community had a name for most people. Founding Members hold a permanent place in Anime Nigeria\'s history.',
            'artwork' => $svg('ach-founding-member.svg'), 'is_hidden' => false, 'group_key' => 'founding-member',
            'rule' => ['type' => 'founding_window', 'days' => $foundingDays],
        ],
        'first-comment' => [
            'name' => 'First Comment',
            'description' => 'Posted your first comment.',
            'story' => 'Every conversation starts with one voice. Yours just joined in.',
            'artwork' => $svg('ach-first-comment.svg'), 'is_hidden' => false, 'group_key' => 'community-contributor',
            'rule' => ['type' => 'comment_count', 'threshold' => 1],
        ],
        'comments-25' => [
            'name' => '25 Comments',
            'description' => 'Posted 25 comments.',
            'story' => 'Twenty-five comments in, and people have started to look out for what you have to say.',
            'artwork' => $svg('ach-comments-25.svg'), 'is_hidden' => false, 'group_key' => 'community-contributor',
            'rule' => ['type' => 'comment_count', 'threshold' => 25],
        ],
        'comments-50' => [
            'name' => '50 Comments',
            'description' => 'Posted 50 comments.',
            'story' => 'Fifty comments. You are not just reading along, you are part of what makes the discussion worth reading.',
            'artwork' => $svg('ach-comments-50.svg'), 'is_hidden' => false, 'group_key' => 'community-contributor',
            'rule' => ['type' => 'comment_count', 'threshold' => 50],
        ],
        'comments-100' => [
            'name' => '100 Comments',
            'description' => 'Posted 100 comments.',
            'story' => 'A hundred comments. You have helped keep the conversation going, one reply at a time.',
            'artwork' => $svg('ach-comments-100.svg'), 'is_hidden' => false, 'group_key' => 'community-contributor',
            'rule' => ['type' => 'comment_count', 'threshold' => 100],
        ],
    ],
];