<?php
namespace App\Services;

use App\Database\Database;
use App\Models\UserPreference;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Personal preferences. One mechanism for admin, moderator and member:
 * time zone, optional in-app notifications, optional emails.
 * Always scoped to a user id the SERVER decided on; never read one from a request.
 */
final class PreferencesService {
    public const DEFAULT_TIMEZONE = 'Africa/Lagos';
    public const DEFAULT_ACCENT = 'sakura';

    /** Saveable accent colors (id => label). Keep in step with $accent-palette (SCSS) and ACCENT_OPTIONS (accent-color.js). */
    public const ACCENTS = [
        'sakura' => 'Sakura', 'crimson' => 'Crimson', 'amethyst' => 'Amethyst', 'azure' => 'Azure',
        'lime' => 'Lime', 'amber' => 'Amber', 'teal' => 'Teal', 'orange' => 'Orange',
    ];

    private static ?self $instance = null;
    /** @var array<string, true>|null */
    private static ?array $zoneIds = null;

    public function __construct(private UserPreference $preferences) {}

    public static function make(): self {
        return self::$instance ??= new self(new UserPreference(Database::connection()));
    }

    public function forUser(int $userId): array {
        $row = $this->preferences->find($userId);
        $timezone = self::resolveTimezone($row['timezone'] ?? null);
        $savedAccent = $row['accent'] ?? null;
        $accentValid = is_string($savedAccent) && isset(self::ACCENTS[$savedAccent]);
        $accent = $accentValid ? $savedAccent : self::DEFAULT_ACCENT;

        return [
            'timezone' => $timezone,
            'timezone_offset' => self::offsetLabel($timezone),
            'accent' => $accent,
            'accent_label' => self::ACCENTS[$accent],
            'accent_saved' => $accentValid,
            'notifications_enabled' => $row === null ? true : (bool) $row['notifications_enabled'],
            'optional_emails_enabled' => $row === null ? true : (bool) $row['optional_emails_enabled'],
        ];
    }

    public function timezone(int $userId): string {
        return self::resolveTimezone($this->preferences->find($userId)['timezone'] ?? null);
    }

    /**
     * Partial update. Only known keys are read, so a request can never write anything else.
     * @return array{success:bool, errors:array<string,string>, preferences:?array}
     */
    public function update(int $userId, array $input): array {
        $changes = [];
        $errors = [];

        if (array_key_exists('timezone', $input)) {
            $timezone = is_string($input['timezone']) ? trim($input['timezone']) : '';

            if (self::isValidTimezone($timezone)) {
                $changes['timezone'] = $timezone;
            } else {
                $errors['timezone'] = 'Choose a valid time zone.';
            }
        }

        if (array_key_exists('accent', $input)) {
            $accent = is_string($input['accent']) ? trim($input['accent']) : '';

            if (isset(self::ACCENTS[$accent])) {
                $changes['accent'] = $accent;
            } else {
                $errors['accent'] = 'Choose a valid accent color.';
            }
        }

        foreach (UserPreference::FLAGS as $flag) {
            if (!array_key_exists($flag, $input)) {
                continue;
            }

            if (is_bool($input[$flag])) {
                $changes[$flag] = $input[$flag];
            } else {
                $errors[$flag] = 'Invalid value.';
            }
        }

        if (!$errors && !$changes) {
            $errors['general'] = 'No changes were provided.';
        }

        if ($errors) {
            return ['success' => false, 'errors' => $errors, 'preferences' => null];
        }

        $this->preferences->save($userId, $changes);

        return ['success' => true, 'errors' => [], 'preferences' => $this->forUser($userId)];
    }

    public static function isValidTimezone(string $timezone): bool {
        self::$zoneIds ??= array_fill_keys(DateTimeZone::listIdentifiers(), true);

        return isset(self::$zoneIds[$timezone]);
    }

    /** @return list<array{id:string, offset:string}> Valid IANA identifiers from PHP's own database. */
    public static function timezones(): array {
        $list = [];

        foreach (DateTimeZone::listIdentifiers() as $id) {
            $list[] = ['id' => $id, 'offset' => self::offsetLabel($id)];
        }

        return $list;
    }

    /** Current UTC offset of a zone, e.g. "UTC+01:00". */
    public static function offsetLabel(string $timezone): string {
        $seconds = (new DateTimeZone($timezone))->getOffset(new DateTimeImmutable('now', new DateTimeZone('UTC')));
        $abs = abs($seconds);

        return sprintf('UTC%s%02d:%02d', $seconds < 0 ? '-' : '+', intdiv($abs, 3600), intdiv($abs % 3600, 60));
    }

    private static function resolveTimezone(?string $stored): string {
        return $stored !== null && self::isValidTimezone($stored) ? $stored : self::DEFAULT_TIMEZONE;
    }
}