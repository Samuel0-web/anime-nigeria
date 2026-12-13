<?php
declare(strict_types=1);

namespace App\Services\Awards;

use App\Core\Logger;
use App\Database\AnaaTriggers;
use App\Database\Database;
use App\Models\AnaaCategory;
use App\Models\AnaaEdition;
use App\Models\AnaaOfficialNominee;
use App\Models\AnaaPhaseWindow;
use App\Models\AnaaPotentialNominee;
use App\Models\AnaaResults;
use App\Models\AnaaRunoff;
use App\Models\AnaaVote;
use App\Models\AnaaWinner;
use DateTimeImmutable;
use PDO;

/**
 * The read-only picture behind the Anime Awards Overview page: the active edition, where it stands, what
 * comes next, the edition history and the state of the database protection. It only reads, and it is
 * the single source for both the page and GET /admin/api/anaa/overview.
 */
final class DashboardService {
    private const ISO = 'Y-m-d\TH:i:s\Z';
    private const SETUP = '/admin/awards/anaa/setup';
    private const RESULTS = '/admin/awards/anaa/results';

    private static ?self $instance = null;

    public function __construct(private PDO $db, private AnaaEdition $editions, private AnaaPhaseWindow $windows,
        private AnaaCategory $categories, private AnaaPotentialNominee $potential, private AnaaOfficialNominee $official,
        private AnaaVote $votes, private AnaaResults $results, private AnaaRunoff $runoffs, private AnaaWinner $winners
    ) {}

    public static function make(): self {
        $db = Database::connection();

        return self::$instance ??= new self($db, new AnaaEdition($db), new AnaaPhaseWindow($db), new AnaaCategory($db),
            new AnaaPotentialNominee($db), new AnaaOfficialNominee($db), new AnaaVote($db), new AnaaResults($db),
            new AnaaRunoff($db), new AnaaWinner($db));
    }

    public function overview(?DateTimeImmutable $now = null): array {
        $now ??= DailyWindow::now();
        $active = $this->editions->active();

        return [
            'now' => $now->format(self::ISO),
            'edition' => $active === null ? null : $this->summary($active, $now),
            'editions' => $this->history(),
            'protection' => $this->protection(),
        ];
    }

    private function summary(array $edition, DateTimeImmutable $now): array {
        $id = (int) $edition['id'];
        $phase = (string) $edition['phase'];
        $windows = $this->windows->forEdition($id);
        $current = in_array($phase, ['nominations', 'voting'], true) ? ($windows[$phase] ?? null) : null;
        $runoffs = $this->runoffs->forEdition($id);
        $openRunoffs = 0;

        foreach ($runoffs as $runoff) {
            if ($runoff['review_decision'] !== 'voided' && PhaseStatus::windowState($runoff, $now)['period'] !== 'closed') {
                $openRunoffs++;
            }
        }

        $categories = array_filter($this->categories->forEdition($id), static fn (array $c): bool => (int) $c['is_active'] === 1);
        $latest = $this->results->latestRevision($id);

        $summary = [
            'id' => $id,
            'year' => (int) $edition['award_year'],
            'phase' => $phase,
            'status' => PhaseStatus::derive($phase, $current, $now)['status'],
            'eligibility' => ['start' => $edition['eligibility_start'], 'end' => $edition['eligibility_end']],
            'runoff' => [
                'configured' => $edition['runoff_configured_at'] !== null,
                'voter_scope' => $edition['runoff_voter_scope'],
                'duration_days' => $edition['runoff_duration_days'] === null ? null : (int) $edition['runoff_duration_days'],
            ],
            'windows' => [
                'nominations' => $this->windowPayload($windows['nominations'] ?? null, $now),
                'voting' => $this->windowPayload($windows['voting'] ?? null, $now),
            ],
            'counts' => [
                'categories' => count($categories),
                'shortlisted' => (int) array_sum($this->potential->countByCategory($id)),
                'official_nominees' => count($this->official->forEdition($id)),
                'votes' => (int) array_sum(array_column($this->votes->tally($id), 'votes')),
                'runoffs' => count($runoffs),
                'open_runoffs' => $openRunoffs,
                'winners' => count($this->winners->forEdition($id)),
            ],
            'revision' => $latest === null ? null : ['number' => (int) $latest['revision'], 'confirmed' => $latest['confirmed_at'] !== null],
            'checklist' => $phase === 'coming_soon' ? $this->checklist($id) : null,
        ];
        $summary['next'] = $this->nextStep($summary);

        return $summary;
    }

    /** @return array<string, mixed>|null */
    private function windowPayload(?array $row, DateTimeImmutable $now): ?array {
        if ($row === null) {
            return null;
        }

        $state = PhaseStatus::windowState($row, $now);

        return [
            'first_day' => $row['first_day'],
            'last_day' => $row['last_day'],
            'opens_at' => $row['opens_at'],
            'closes_at' => $row['closes_at'],
            'closed_early_at' => $row['closed_early_at'] ?? null,
            'period' => $state['period'],
            'accepting' => (bool) $state['accepting'],
            'next_opens_at' => $state['next_opens_at'],
        ];
    }

    /** @return array{ready: bool, items: list<array{label: string, passed: bool, detail: ?string}>}|null */
    private function checklist(int $editionId): ?array {
        $result = PhaseService::make()->checklist($editionId, 'start_nominations');

        if (empty($result['success'])) {
            return null;
        }

        return [
            'ready' => (bool) $result['ready'],
            'items' => array_map(static fn (array $item): array => [
                'label' => (string) $item['label'], 'passed' => (bool) $item['passed'], 'detail' => $item['detail'],
            ], $result['items']),
        ];
    }

    private function nextStep(array $s): array {
        $status = $s['status'];
        $review = in_array($status, ['awaiting_review', 'ready_for_transition'], true);

        switch ($s['phase']) {
            case 'coming_soon':
                $failed = $s['checklist'] === null ? 0 : count(array_filter($s['checklist']['items'], static fn (array $i): bool => !$i['passed']));

                if ($s['checklist'] !== null && $failed === 0) {
                    return $this->step('action', 'Ready to open nominations', 'Every setup check passes.', self::SETUP . '#shortlists', 'Open nominations');
                }

                return $this->step('action', 'Finish setting up the edition', $failed > 0
                    ? "{$failed} setup " . ($failed === 1 ? 'check needs' : 'checks need') . ' attention before nominations can open.'
                    : 'Set up the edition, its periods, categories and shortlists.', self::SETUP, 'Go to Setup');

            case 'nominations':
                if ($review) {
                    return $this->step('attention', 'Review the nominations',
                        'The nominations period has ended. Rank the candidates and confirm the official nominees.', self::RESULTS, 'Go to review');
                }

                return $this->step('info', $status === 'scheduled' ? 'Nominations open soon' : 'Nominations are open',
                    $status === 'scheduled' ? 'The nominations period has not started yet.'
                        : 'Members can nominate once per category each UTC day. Nothing is needed until the period ends.', null, null);

            case 'voting':
                if ($s['counts']['open_runoffs'] > 0) {
                    return $this->step('info', 'Runoffs are open',
                        'Members are voting in the tied categories. You can close them early from Review & results.', self::RESULTS, 'Open Review & results');
                }

                if ($review) {
                    return $this->step('attention', 'Calculate and review the results',
                        'Voting has ended. Calculate the results, deal with any ties, then confirm and publish the winners.', self::RESULTS, 'Go to results');
                }

                return $this->step('info', $status === 'scheduled' ? 'Voting opens soon' : 'Voting is open',
                    $status === 'scheduled' ? 'The voting period has not started yet.'
                        : 'Members can vote once per category each UTC day. Nothing is needed until the period ends.', null, null);

            case 'winners':
                return $this->step('done', 'Winners are published', 'This edition is complete.', null, null);

            default:
                return $this->step('info', 'Nothing to do', '', null, null);
        }
    }

    private function step(string $tone, string $title, string $text, ?string $href, ?string $label): array {
        return ['tone' => $tone, 'title' => $title, 'text' => $text, 'href' => $href, 'label' => $label];
    }

    /** @return list<array{id: int, year: int, phase: string, status: string, active: bool}> */
    private function history(): array {
        $items = [];

        foreach (EditionService::make()->list() as $edition) {
            $items[] = [
                'id' => (int) ($edition['id'] ?? 0),
                'year' => (int) ($edition['award_year'] ?? 0),
                'phase' => (string) ($edition['phase'] ?? ''),
                'status' => (string) ($edition['status'] ?? ''),
                'active' => !empty($edition['is_active']),
            ];
        }

        return $items;
    }

    /** @return array{state: string, expected: int, missing: int, last: ?array<string, mixed>} */
    private function protection(): array {
        try {
            $status = AnaaTriggers::status($this->db);
            $last = $status['last_event'];

            return [
                'state' => $status['state'],
                'expected' => $status['expected'],
                'missing' => count($status['missing']),
                'last' => $last === null ? null : [
                    'event' => $last['event'], 'reason' => $last['reason'], 'db_error' => $last['db_error'], 'at' => $last['created_at'],
                ],
            ];
        } catch (\Throwable $e) {
            Logger::error($e);

            return ['state' => 'unknown', 'expected' => 0, 'missing' => 0, 'last' => null];
        }
    }
}