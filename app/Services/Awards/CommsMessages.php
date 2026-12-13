<?php
declare(strict_types=1);

namespace App\Services\Awards;

/**
 * The words of every awards communication. Pure: no database, no clock. Values are plain text; the email
 * template and the notification service escape them when they render. Member messages go out by email and in-app
 * (staff by email only); staff heads-ups are in-app only and only tell staff that something needs review: nothing
 * here, or anywhere in the dispatcher, calculates results or changes a phase.
 */
final class CommsMessages {
    public const ROUTES = [
        'overview' => '/member/awards/overview',
        'nominations' => '/member/awards/nominations',
        'voting' => '/member/awards/voting',
        'winners' => '/member/awards/winners',
    ];

    public const STAFF_URL = '/admin/awards/anaa/results';

    /**
     * @param ?string $lastDay the last day of the period or runoff (YYYY-MM-DD), null for winners
     * @param list<string> $categories category names, for the runoff messages
     * @return array{subject: string, heading: string, paragraphs: list<string>, cta: array{label: string, path: string}, in_app: array{title: string, description: string}}
     */
    public static function member(string $kind, int $year, ?string $lastDay = null, array $categories = []): array {
        $date = $lastDay === null ? '' : DailyWindow::parseDay($lastDay)->format('j F Y');
        $window = 'between 06:00 and 24:00 UTC';
        $names = implode(', ', $categories);
        $tied = $names === '' ? 'You can vote in the tied categories.' : "You can vote in: {$names}.";

        // tail (subject end and heading), paragraphs, button label, route, in-app description
        $copy = match ($kind) {
            'nominations_open' => ['Nominations are open',
                ["Nominations for the {$year} Anime Nigeria Anime Awards are now open. You can nominate once in every category each day, {$window}, until {$date}."],
                'Nominate now', 'nominations', "Nominate once in every category each day until {$date}."],
            'nominations_closing' => ['Nominations close soon',
                ["Nominations for the {$year} awards close after {$date} (UTC).", 'If you have not nominated yet, there is still time.'],
                'Nominate now', 'nominations', "The last day to nominate is {$date}."],
            'periodic_nominations' => ['Nominations are still open',
                ["Nominations for the {$year} awards are open until {$date}. You can nominate once in every category each day, {$window}, and every day counts."],
                'Nominate now', 'nominations', "Open until {$date}. Nominate once in every category each day."],
            'voting_open' => ['Voting is open',
                ["Voting for the {$year} Anime Nigeria Anime Awards is now open. You can vote once in every category each day, {$window}, until {$date}."],
                'Vote now', 'voting', "Vote once in every category each day until {$date}."],
            'voting_closing' => ['Voting closes soon',
                ["Voting for the {$year} awards closes after {$date} (UTC).", 'If you have not voted yet, there is still time.'],
                'Vote now', 'voting', "The last day to vote is {$date}."],
            'periodic_voting' => ['Voting is still open',
                ["Voting for the {$year} awards is open until {$date}. You can vote once in every category each day, {$window}, and every day counts."],
                'Vote now', 'voting', "Open until {$date}. Vote once in every category each day."],
            'runoff_open' => ['A runoff vote is open',
                ['Some categories ended in a tie for first place, so the tied nominees are going to a runoff.', $tied,
                    "The runoff runs until {$date}, with the same daily voting window, {$window}."],
                'Vote in the runoff', 'voting', "Tied categories are going to a runoff. Vote until {$date}."],
            'runoff_closing' => ['Runoff voting closes soon',
                ["Runoff voting closes after {$date} (UTC).", $tied],
                'Vote in the runoff', 'voting', "The last day to vote in the runoff is {$date}."],
            'winners_published' => ['The winners are in',
                ["The winners of the {$year} Anime Nigeria Anime Awards have been announced.", 'See who took home each award.'],
                'See the winners', 'winners', "The {$year} Anime Nigeria Anime Awards winners have been announced."],
            default => throw new \InvalidArgumentException("Unknown message kind '{$kind}'."),
        };

        [$tail, $paragraphs, $label, $route, $summary] = $copy;

        return [
            'subject' => "Anime Nigeria Anime Awards {$year}: {$tail}",
            'heading' => $tail,
            'paragraphs' => $paragraphs,
            'cta' => ['label' => $label, 'path' => self::ROUTES[$route]],
            'in_app' => ['title' => $tail, 'description' => $summary],
        ];
    }

    /** @return array{title: string, description: string, url: string, cta: string} */
    public static function staff(string $kind, int $year): array {
        [$title, $description] = match ($kind) {
            'review_nominations' => ['Nominations have ended: review needed',
                "The {$year} nominations period has closed. Generate the rankings and confirm the official nominees."],
            'review_voting' => ['Voting has ended: results need review',
                "The {$year} voting period has closed. An administrator needs to calculate the results and review them."],
            'runoffs_closed' => ['All runoffs have closed',
                "Every runoff of the {$year} edition has closed. An administrator needs to calculate the results again and review them."],
            default => throw new \InvalidArgumentException("Unknown staff message kind '{$kind}'."),
        };

        return ['title' => $title, 'description' => $description, 'url' => self::STAFF_URL, 'cta' => 'Open Review & results'];
    }
}