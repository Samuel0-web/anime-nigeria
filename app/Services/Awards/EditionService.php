<?php
declare(strict_types=1);

namespace App\Services\Awards;

use App\Database\Database;
use App\Models\AnaaEdition;
use App\Models\AnaaPhaseWindow;
use App\Services\AuditService;
use App\Services\AnnouncementService;
use App\Support\ImageUpload;
use DateTimeImmutable;

/**
 * Editions: create, configure, activate, present. Every mutation locks the edition row first, so it
 * is serialised with phase transitions and with participation. Archived and winners-phase editions
 * are read-only here; the check is server-side, not just a hidden button.
 */
final class EditionService {
    public const VOTER_SCOPES = ['all_members', 'original_voters'];
    public const FALLBACK_METHODS = ['admin_selection'];

    /** Settings that define what members nominate from. Fixed once the edition leaves coming_soon. */
    private const LOCKED_AFTER_START = ['award_year', 'eligibility_start', 'eligibility_end',
        'default_shortlist_size', 'default_official_limit'];

    private const ISO = 'Y-m-d\TH:i:s\Z';
    private const IMAGE_MAX_BYTES = 5 * 1024 * 1024;

    private static ?self $instance = null;

    public function __construct(private AnaaEdition $editions, private AnaaPhaseWindow $windows,
        private ?ImageUpload $images = null
    ) {}

    private function uploader(): ImageUpload {
        return $this->images ??= new ImageUpload('anaa', self::IMAGE_MAX_BYTES);
    }

    public static function make(): self {
        $db = Database::connection();

        return self::$instance ??= new self(new AnaaEdition($db), new AnaaPhaseWindow($db));
    }

    // =========================================================================
    // Reading
    // =========================================================================
    /** @return list<array<string, mixed>> Newest year first. */
    public function list(): array {
        $now = DailyWindow::now();

        return array_map(
            fn (array $row): array => $this->present($row, $this->windows->forEdition((int) $row['id']), $now),
            $this->editions->all()
        );
    }

    public function get(int $id): ?array {
        $row = $this->editions->find($id);

        return $row === null ? null : $this->present($row, $this->windows->forEdition($id), DailyWindow::now());
    }

    public function active(): ?array {
        $row = $this->editions->active();

        return $row === null ? null
            : $this->present($row, $this->windows->forEdition((int) $row['id']), DailyWindow::now());
    }

    // =========================================================================
    // Writing
    // =========================================================================
    public function create(array $input, array $user): array {
        return Result::run(function () use ($input, $user): array {
            Guard::staff($user);
            [$values, $errors] = $this->validate($input, null);

            if (!isset($values['award_year']) && !isset($errors['award_year'])) {
                $errors['award_year'] = 'Award year is required.';
            }

            if ($errors !== []) {
                throw new AwardsException('Please fix the highlighted fields.', 422, $errors);
            }

            return Database::transaction(function () use ($values, $user): array {
                $year = (int) $values['award_year'];

                if ($this->editions->findByYear($year) !== null) {
                    throw new AwardsException('Please fix the highlighted fields.', 422,
                        ['award_year' => "An edition for {$year} already exists."]);
                }

                // The first edition becomes the active one. The UNIQUE index on is_active is the
                // real guard if two requests race here.
                $activate = $this->editions->active() === null;
                $row = [
                    'award_year' => $year,
                    'description' => $values['description'] ?? null,
                    'hero_image' => $values['hero_image'] ?? null,
                    'hero_image_alt' => $values['hero_image_alt'] ?? null,
                    'eligibility_start' => $values['eligibility_start'] ?? null,
                    'eligibility_end' => $values['eligibility_end'] ?? null,
                    'default_shortlist_size' => $values['default_shortlist_size'] ?? 15,
                    'default_official_limit' => $values['default_official_limit'] ?? 5,
                    'reminder_lead_hours' => $values['reminder_lead_hours'] ?? 48,
                    'periodic_email_days' => $values['periodic_email_days'] ?? 5,
                    'runoff_voter_scope' => 'all_members',
                    'runoff_duration_days' => 3,
                    'runoff_fallback_method' => 'admin_selection',
                    'created_by' => (int) $user['id'],
                ];

                try {
                    $id = $this->editions->create($row + ['is_active' => $activate]);
                } catch (\PDOException $e) {
                    if (!self::isDuplicate($e)) {
                        throw $e;
                    }

                    if ($this->editions->findByYear($year) !== null) {
                        throw new AwardsException('Please fix the highlighted fields.', 422,
                            ['award_year' => "An edition for {$year} already exists."]);
                    }

                    $activate = false; // someone else became active between the check and the insert
                    $id = $this->editions->create($row + ['is_active' => false]);
                }

                AuditService::record('anaa.edition.created', 'anaa_edition', (string) $id, 'success',
                    ['award_year' => $year, 'activated' => $activate], AuditService::actorFrom($user));

                return Result::ok(['edition' => $this->presentById($id)], 'Edition created.');
            });
        });
    }

    public function update(int $id, array $input, array $user): array {
        return Result::run(function () use ($id, $input, $user): array {
            Guard::staff($user);

            return Database::transaction(function () use ($id, $input, $user): array {
                $edition = $this->editions->find($id, true);

                if ($edition === null) {
                    throw new AwardsException('Edition not found.', 404);
                }

                self::assertWritable($edition);
                [$values, $errors] = $this->validate($input, $edition);

                if ($edition['phase'] !== 'coming_soon') {
                    foreach (self::LOCKED_AFTER_START as $field) {
                        if (array_key_exists($field, $values) && !self::same($values[$field], $edition[$field] ?? null)) {
                            $errors[$field] = 'This setting is locked once nominations have opened.';
                        }
                    }
                }

                if (isset($values['award_year']) && !isset($errors['award_year'])
                    && (int) $values['award_year'] !== (int) $edition['award_year']
                ) {
                    $other = $this->editions->findByYear((int) $values['award_year']);

                    if ($other !== null) {
                        $errors['award_year'] = "An edition for {$values['award_year']} already exists.";
                    }
                }

                if ($errors !== []) {
                    throw new AwardsException('Please fix the highlighted fields.', 422, $errors);
                }

                $changed = [];
                $updates = [];

                foreach ($values as $field => $value) {
                    if (!self::same($value, $edition[$field] ?? null)) {
                        $changed[] = $field;
                        $updates[$field] = $value;
                    }
                }

                if ($changed === []) {
                    return Result::ok(['edition' => $this->presentById($id)], 'No changes to save.');
                }

                try {
                    $this->editions->update($id, $updates);
                } catch (\PDOException $e) {
                    if (self::isDuplicate($e)) {
                        throw new AwardsException('Please fix the highlighted fields.', 422,
                            ['award_year' => 'An edition for that year already exists.']);
                    }

                    throw $e;
                }

                AuditService::record('anaa.edition.updated', 'anaa_edition', (string) $id, 'success',
                    ['award_year' => (int) ($updates['award_year'] ?? $edition['award_year']), 'changed' => $changed],
                    AuditService::actorFrom($user));

                return Result::ok(['edition' => $this->presentById($id)], 'Edition updated.');
            });
        });
    }

    /**
     * Saves the runoff rules and stamps them as confirmed. startVoting (Stage 3) refuses until the
     * stamp exists. The rules lock when the edition enters the voting phase.
     */
    public function saveRunoff(int $id, array $input, array $user): array {
        return Result::run(function () use ($id, $input, $user): array {
            Guard::staff($user);
            $errors = [];
            $scope = is_string($input['voter_scope'] ?? null) ? trim($input['voter_scope']) : '';
            $fallback = is_string($input['fallback_method'] ?? null) ? trim($input['fallback_method']) : '';
            $days = Input::intIn($input['duration_days'] ?? null, 1, 14);

            if (!in_array($scope, self::VOTER_SCOPES, true)) {
                $errors['voter_scope'] = 'Choose who can vote in a runoff.';
            }

            if ($days === null) {
                $errors['duration_days'] = 'Enter a duration between 1 and 14 days.';
            }

            if (!in_array($fallback, self::FALLBACK_METHODS, true)) {
                $errors['fallback_method'] = 'Choose a fallback method.';
            }

            if ($errors !== []) {
                throw new AwardsException('Please fix the highlighted fields.', 422, $errors);
            }

            return Database::transaction(function () use ($id, $user, $scope, $days, $fallback): array {
                $edition = $this->editions->find($id, true);

                if ($edition === null) {
                    throw new AwardsException('Edition not found.', 404);
                }

                self::assertWritable($edition);

                if (!in_array($edition['phase'], ['coming_soon', 'nominations'], true)) {
                    throw new AwardsException('Runoff rules are locked once voting begins.', 409);
                }

                $this->editions->update($id, [
                    'runoff_voter_scope' => $scope,
                    'runoff_duration_days' => $days,
                    'runoff_fallback_method' => $fallback,
                    'runoff_configured_at' => DailyWindow::now()->format(DailyWindow::DATETIME_FORMAT),
                ]);

                AuditService::record('anaa.edition.runoff_configured', 'anaa_edition', (string) $id, 'success', [
                    'award_year' => (int) $edition['award_year'], 'voter_scope' => $scope,
                    'duration_days' => $days, 'fallback_method' => $fallback,
                ], AuditService::actorFrom($user));

                return Result::ok(['edition' => $this->presentById($id)], 'Runoff rules saved.');
            });
        });
    }

    public function activate(int $id, array $user): array {
        return Result::run(function () use ($id, $user): array {
            Guard::staff($user);

            return Database::transaction(function () use ($id, $user): array {
                $edition = $this->editions->find($id, true);

                if ($edition === null) {
                    throw new AwardsException('Edition not found.', 404);
                }

                if ($edition['archived_at'] !== null || $edition['phase'] === 'archived') {
                    throw new AwardsException('An archived edition cannot be activated.', 409);
                }

                if ($edition['is_active'] !== null && (int) $edition['is_active'] === 1) {
                    return Result::ok(['edition' => $this->presentById($id)], 'This edition is already active.');
                }

                $conflict = new AwardsException(
                    'Another edition is already active. Archive it before activating this one.', 409
                );

                if ($this->editions->otherActiveExists($id)) {
                    throw $conflict;
                }

                try {
                    $this->editions->setActive($id, true);
                } catch (\PDOException $e) {
                    throw self::isDuplicate($e) ? $conflict : $e;
                }

                AuditService::record('anaa.edition.activated', 'anaa_edition', (string) $id, 'success',
                    ['award_year' => (int) $edition['award_year']], AuditService::actorFrom($user));

                return Result::ok(['edition' => $this->presentById($id)], 'Edition activated.');
            });
        });
    }

    /**
     * Sets or replaces the hero image from an upload ($files['image']). The previous file is removed only
     * after the commit, and only if ImageUpload created it.
     */
    public function setHeroImage(int $id, array $files, array $user): array {
        return Result::run(function () use ($id, $files, $user): array {
            Guard::staff($user);
            $images = $this->uploader();
            $upload = null;
            $obsolete = null;

            try {
                $result = Database::transaction(function () use (&$upload, &$obsolete, $images, $id, $files, $user): array {
                    $edition = $this->editions->find($id, true);

                    if ($edition === null) {
                        throw new AwardsException('Edition not found.', 404);
                    }

                    self::assertWritable($edition);

                    if (!$images->hasUpload($files, 'image')) {
                        throw new AwardsException('Please fix the highlighted fields.', 422, ['hero_image' => 'Choose an image.']);
                    }

                    $problem = $images->inspect($files['image']);

                    if ($problem !== null) {
                        throw new AwardsException('Please fix the highlighted fields.', 422, ['hero_image' => $problem]);
                    }

                    $upload = $images->store($files['image']);

                    if ($upload === null) {
                        throw new AwardsException('Please fix the highlighted fields.', 422,
                            ['hero_image' => 'Unable to save the image. Please try again.']);
                    }

                    $this->editions->update($id, ['hero_image' => $upload['publicPath']]);
                    $obsolete = $edition['hero_image'];

                    AuditService::record('anaa.edition.updated', 'anaa_edition', (string) $id, 'success',
                        ['award_year' => (int) $edition['award_year'], 'changed' => ['hero_image']],
                        AuditService::actorFrom($user));

                    return Result::ok(['edition' => $this->presentById($id)], 'Hero image saved.');
                });
            } catch (\Throwable $e) {
                $images->delete($upload['publicPath'] ?? null);
                throw $e;
            }

            $images->delete($obsolete);

            return $result;
        });
    }

    /** Removes the hero image and its description. */
    public function removeHeroImage(int $id, array $user): array {
        return Result::run(function () use ($id, $user): array {
            Guard::staff($user);
            $images = $this->uploader();
            $obsolete = null;

            $result = Database::transaction(function () use (&$obsolete, $id, $user): array {
                $edition = $this->editions->find($id, true);

                if ($edition === null) {
                    throw new AwardsException('Edition not found.', 404);
                }

                self::assertWritable($edition);

                if ($edition['hero_image'] === null || $edition['hero_image'] === '') {
                    return Result::ok(['edition' => $this->presentById($id)], 'There is no image to remove.');
                }

                $this->editions->update($id, ['hero_image' => null, 'hero_image_alt' => null]);
                $obsolete = $edition['hero_image'];

                AuditService::record('anaa.edition.updated', 'anaa_edition', (string) $id, 'success',
                    ['award_year' => (int) $edition['award_year'], 'changed' => ['hero_image', 'hero_image_alt']],
                    AuditService::actorFrom($user));

                return Result::ok(['edition' => $this->presentById($id)], 'Hero image removed.');
            });

            $images->delete($obsolete);

            return $result;
        });
    }

    // =========================================================================
    // Presentation
    // =========================================================================
    /**
     * @param array<string, mixed> $edition
     * @param array<string, array<string, mixed>> $windows keyed by phase
     */
    public function present(array $edition, array $windows, DateTimeImmutable $now): array {
        $phase = (string) $edition['phase'];
        $current = in_array($phase, ['nominations', 'voting'], true) ? ($windows[$phase] ?? null) : null;
        $derived = PhaseStatus::derive($phase, $current, $now);
        $configuredAt = $edition['runoff_configured_at'];

        return [
            'id' => (int) $edition['id'],
            'award_year' => (int) $edition['award_year'],
            'is_active' => $edition['is_active'] !== null && (int) $edition['is_active'] === 1,
            'phase' => $phase,
            'status' => $derived['status'],
            'read_only' => $edition['archived_at'] !== null || in_array($phase, ['winners', 'archived'], true),
            'description' => $edition['description'],
            'hero_image' => $edition['hero_image'],
            'hero_image_url' => AnnouncementService::resolveImageUrl($edition['hero_image']),
            'hero_image_alt' => $edition['hero_image_alt'],
            'eligibility' => ['start' => $edition['eligibility_start'], 'end' => $edition['eligibility_end']],
            'defaults' => [
                'shortlist_size' => (int) $edition['default_shortlist_size'],
                'official_limit' => (int) $edition['default_official_limit'],
            ],
            'reminder_lead_hours' => (int) $edition['reminder_lead_hours'],
            'periodic_email_days' => (int) $edition['periodic_email_days'],
            'runoff' => [
                'voter_scope' => $edition['runoff_voter_scope'],
                'duration_days' => $edition['runoff_duration_days'] === null ? null : (int) $edition['runoff_duration_days'],
                'fallback_method' => $edition['runoff_fallback_method'],
                'confirmed' => $configuredAt !== null,
                'configured_at' => self::iso($configuredAt),
            ],
            'windows' => [
                'nominations' => isset($windows['nominations']) ? self::presentWindow($windows['nominations'], $now) : null,
                'voting' => isset($windows['voting']) ? self::presentWindow($windows['voting'], $now) : null,
            ],
            'window' => $derived['window'],
            'shortlist_published_at' => self::iso($edition['shortlist_published_at']),
            'winners_published_at' => self::iso($edition['winners_published_at']),
            'archived_at' => self::iso($edition['archived_at']),
        ];
    }

    /** @param array<string, mixed> $window */
    public static function presentWindow(array $window, DateTimeImmutable $now): array {
        $early = empty($window['closed_early_at']) ? null : DailyWindow::parse((string) $window['closed_early_at']);

        return [
            'first_day' => (string) $window['first_day'],
            'last_day' => (string) $window['last_day'],
            'opens_at' => self::iso((string) $window['opens_at']),
            'closes_at' => self::iso((string) $window['closes_at']),
            'closed_early_at' => self::iso($window['closed_early_at'] ?? null),
            'review_confirmed_at' => self::iso($window['review_confirmed_at'] ?? null),
            'state' => DailyWindow::state(
                DailyWindow::parse((string) $window['opens_at']),
                DailyWindow::parse((string) $window['closes_at']), $early, $now
            ),
        ];
    }

    /** Archived and winners-phase editions never change through ordinary management. */
    public static function assertWritable(array $edition): void {
        if ($edition['archived_at'] !== null || in_array($edition['phase'], ['winners', 'archived'], true)) {
            throw new AwardsException('This edition is read-only.', 409);
        }
    }

    // =========================================================================
    // Internals
    // =========================================================================
    private function presentById(int $id): array {
        $row = $this->editions->find($id);

        if ($row === null) {
            throw new AwardsException('Edition not found.', 404);
        }

        return $this->present($row, $this->windows->forEdition($id), DailyWindow::now());
    }

    /**
     * Validates only the keys present in $input. Cross-field rules use the stored row for the keys
     * that were not sent.
     *
     * @return array{0: array<string, mixed>, 1: array<string, string>}
     */
    private function validate(array $input, ?array $current): array {
        $values = [];
        $errors = [];
        $has = static fn (string $key): bool => array_key_exists($key, $input);

        if ($has('award_year')) {
            $year = Input::intIn($input['award_year'], 2000, 2100);
            $year === null ? $errors['award_year'] = 'Enter a year between 2000 and 2100.'
                : $values['award_year'] = $year;
        }

        $this->textField($input, 'description', 2000, true, 'Description', $values, $errors);
        $this->textField($input, 'hero_image_alt', 200, false, 'Image description', $values, $errors);

        if ($has('hero_image')) {
            $raw = $input['hero_image'];

            if ($raw === null || $raw === '') {
                $values['hero_image'] = null;
            } elseif (is_string($raw) && Input::validImage(trim($raw))) {
                $values['hero_image'] = trim($raw);
            } else {
                $errors['hero_image'] = 'Choose an uploaded image.';
            }
        }

        foreach (['eligibility_start' => 'start', 'eligibility_end' => 'end'] as $key => $label) {
            if (!$has($key)) {
                continue;
            }

            $raw = $input[$key];

            if ($raw === null || $raw === '') {
                $values[$key] = null;
            } elseif (($day = Input::day($raw)) !== null) {
                $values[$key] = $day;
            } else {
                $errors[$key] = "Enter a valid {$label} date.";
            }
        }

        foreach ([
            'default_shortlist_size' => [1, 200, 'Enter a number between 1 and 200.'],
            'default_official_limit' => [1, 50, 'Enter a number between 1 and 50.'],
            'reminder_lead_hours' => [1, 336, 'Enter a number of hours between 1 and 336.'],
            'periodic_email_days' => [4, 5, 'Choose 4 or 5 days.'],
        ] as $key => [$min, $max, $message]) {
            if (!$has($key)) {
                continue;
            }

            $number = Input::intIn($input[$key], $min, $max);
            $number === null ? $errors[$key] = $message : $values[$key] = $number;
        }

        $merged = $values + ($current ?? []);
        $start = $merged['eligibility_start'] ?? null;
        $end = $merged['eligibility_end'] ?? null;

        if (!isset($errors['eligibility_start'], $errors['eligibility_end'])
            && $start !== null && $end !== null && (string) $end < (string) $start
        ) {
            $errors['eligibility_end'] = 'The end date must not be before the start date.';
        }

        if (!isset($errors['default_shortlist_size']) && !isset($errors['default_official_limit'])
            && (int) ($merged['default_official_limit'] ?? 5) > (int) ($merged['default_shortlist_size'] ?? 15)
        ) {
            $errors['default_official_limit'] = 'Official nominees cannot exceed the shortlist size.';
        }

        return [$values, $errors];
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, string> $errors
     */
    private function textField(array $input, string $key, int $max, bool $multiline, string $label,
        array &$values, array &$errors
    ): void {
        if (!array_key_exists($key, $input)) {
            return;
        }

        $raw = $input[$key];

        if ($raw !== null && !is_string($raw)) {
            $errors[$key] = "{$label} must be text.";
            return;
        }

        $text = $raw === null ? '' : Input::clean($raw, $multiline);

        if (mb_strlen($text) > $max) {
            $errors[$key] = "{$label} must be {$max} characters or fewer.";
            return;
        }

        $values[$key] = $text === '' ? null : $text;
    }

    private static function same(mixed $a, mixed $b): bool {
        return (string) ($a ?? '') === (string) ($b ?? '');
    }

    private static function isDuplicate(\PDOException $e): bool {
        return (int) ($e->errorInfo[1] ?? 0) === 1062;
    }

    private static function iso(?string $dateTime): ?string {
        return $dateTime === null || $dateTime === ''
            ? null : DailyWindow::parse($dateTime)->format(self::ISO);
    }
}