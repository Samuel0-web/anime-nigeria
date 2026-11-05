<?php
namespace App\Services;

use App\Core\Logger;
use App\Database\Database;
use App\Models\AuditLog;

/**
 * The one way to write and read administrative audit records.
 *
 *   AuditService::record('system_config.smtp.updated', 'system_config', 'smtp', 'success',
 *       ['changed' => ['connection']], AuditService::actorFrom($user));
 *
 * WRITING
 *  - Only actions in config/audit_actions.php exist; metadata is an allow-list per action, values
 *    are reduced to short scalars. Request bodies are never accepted, only explicit keys.
 *  - Inside an open transaction a failed write RE-THROWS, so a change can never commit without
 *    its audit row. Outside a transaction a failed write is logged and false is returned.
 *  - Record success only inside the same transaction as the change (it becomes visible on commit).
 *
 * READING: search() filters, counts and paginates in SQL. There is no update or delete anywhere.
 */
final class AuditService {
    public const PER_PAGE = 25;
    public const OUTCOMES = ['success', 'failure', 'denied'];

    private static ?self $instance = null;
    private static ?array $catalog = null;
    private static ?string $requestId = null;

    public function __construct(private AuditLog $logs) {}

    public static function make(): self {
        return self::$instance ??= new self(new AuditLog(Database::connection()));
    }

    public static function actions(): array {
        return self::$catalog ??= require ROOT_PATH . '/config/audit_actions.php';
    }

    /** The privacy-safe snapshot stored with a record. */
    public static function actorFrom(array $user): array {
        $name = trim((string) ($user['fullname'] ?? ''));
        $handle = (string) ($user['username'] ?? '');

        return [
            'id' => isset($user['id']) ? (int) $user['id'] : null,
            'label' => mb_substr($name . ($handle !== '' ? " (@{$handle})" : ''), 0, 150),
            'role' => (string) ($user['role'] ?? ''),
        ];
    }

    public static function record(string $action, string $resourceType, ?string $resourceId, string $outcome,
        array $metadata = [], ?array $actor = null
    ): bool {
        $db = Database::connection();

        try {
            $definition = self::actions()['actions'][$action] ?? null;

            if ($definition === null || $definition['resource'] !== $resourceType
                || !in_array($outcome, self::OUTCOMES, true)
            ) {
                throw new \InvalidArgumentException('Invalid audit record.');
            }

            $clean = self::sanitizeMetadata($metadata, $definition['metadata']);
            $ip = filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP);

            self::make()->logs->insert([
                'request_id' => self::requestId(),
                'actor_user_id' => $actor['id'] ?? null,
                'actor_label' => isset($actor['label']) ? mb_substr((string) $actor['label'], 0, 150) : null,
                'actor_role' => isset($actor['role']) && $actor['role'] !== '' ? mb_substr((string) $actor['role'], 0, 20) : null,
                'action' => $action,
                'resource_type' => $resourceType,
                'resource_id' => $resourceId === null ? null : mb_substr($resourceId, 0, 64),
                'outcome' => $outcome,
                'metadata' => $clean === [] ? null : json_encode($clean, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                'ip_address' => $ip === false ? null : $ip,
            ]);

            return true;
        } catch (\Throwable $e) {
            Logger::error($e);

            if ($db->inTransaction()) {
                throw $e; // never let a change commit without its audit record
            }

            return false;
        }
    }

    /** For denied / rate-limited events that an attacker could trigger repeatedly: capped per actor and IP. */
    public static function recordThrottled(string $action, string $resourceType, ?string $resourceId,
        string $outcome, array $metadata = [], ?array $actor = null
    ): bool {
        try {
            $limiter = new RateLimiter(Database::connection(), $actor['id'] ?? null);

            if ($limiter->tooManyAttempts('audit_event')) {
                return false;
            }

            $limiter->hit('audit_event');
        } catch (\Throwable $e) {
            Logger::error($e);
        }

        return self::record($action, $resourceType, $resourceId, $outcome, $metadata, $actor);
    }

    // =========================================================================
    // Reading
    // =========================================================================
    /** @return array{filters: array, errors: array<string,string>} */
    public function parseFilters(array $query, string $timezone): array {
        $errors = [];
        $filters = [];
        $catalog = self::actions();
        $text = static fn (string $key): string => isset($query[$key]) && is_string($query[$key]) ? trim($query[$key]) : '';

        $q = $text('q');

        if (mb_strlen($q) > 100) {
            $errors['q'] = 'Search is too long.';
        } elseif ($q !== '') {
            $filters['q'] = $q;
        }

        $action = $text('action');

        if ($action !== '') {
            isset($catalog['actions'][$action]) ? $filters['action'] = $action : $errors['action'] = 'Unknown event.';
        }

        $resource = $text('resource');

        if ($resource !== '') {
            isset($catalog['resources'][$resource]) ? $filters['resource'] = $resource : $errors['resource'] = 'Unknown resource.';
        }

        $outcome = $text('outcome');

        if ($outcome !== '') {
            in_array($outcome, self::OUTCOMES, true) ? $filters['outcome'] = $outcome : $errors['outcome'] = 'Unknown outcome.';
        }

        foreach (['from' => false, 'to' => true] as $key => $endOfDay) {
            $value = $text($key);

            if ($value === '') {
                continue;
            }

            $bound = self::dayBound($value, $timezone, $endOfDay);
            $bound === null ? $errors[$key] = 'Enter a valid date.' : $filters[$key] = $bound;
        }

        if (!$errors && isset($filters['from'], $filters['to']) && $filters['from'] >= $filters['to']) {
            $errors['to'] = 'The end date must not be before the start date.';
        }

        return ['filters' => $filters, 'errors' => $errors];
    }

    public function search(array $filters, int $page): array {
        $page = max(1, min(100000, $page));
        $total = $this->logs->count($filters);
        $items = array_map([$this, 'present'], $this->logs->search($filters, self::PER_PAGE, ($page - 1) * self::PER_PAGE));

        return ['items' => $items, 'page' => $page, 'per_page' => self::PER_PAGE, 'total' => $total,
            'pages' => max(1, (int) ceil($total / self::PER_PAGE))];
    }

    // =========================================================================
    // Internals
    // =========================================================================
    private function present(array $row): array {
        $definition = self::actions()['actions'][$row['action']] ?? null;
        $metadata = json_decode((string) ($row['metadata'] ?? ''), true);

        return [
            'id' => (int) $row['id'],
            'at' => gmdate('Y-m-d\TH:i:s\Z', (int) $row['created_ts']),
            'request_id' => (string) $row['request_id'],
            'actor' => (string) ($row['actor_label'] ?? 'System'),
            'actor_role' => (string) ($row['actor_role'] ?? ''),
            'actor_user_id' => $row['actor_user_id'] === null ? null : (int) $row['actor_user_id'],
            'action' => (string) $row['action'],
            'action_label' => $definition['label'] ?? (string) $row['action'],
            'resource_type' => (string) $row['resource_type'],
            'resource_label' => self::actions()['resources'][$row['resource_type']] ?? (string) $row['resource_type'],
            'resource_id' => $row['resource_id'] === null ? null : (string) $row['resource_id'],
            'outcome' => (string) $row['outcome'],
            'metadata' => is_array($metadata) ? $metadata : [],
            'ip_address' => $row['ip_address'] === null ? null : (string) $row['ip_address'],
        ];
    }

    private static function sanitizeMetadata(array $metadata, array $allowed): array {
        $clean = [];

        foreach ($allowed as $key) {
            if (!array_key_exists($key, $metadata) || $metadata[$key] === null) {
                continue;
            }

            $value = $metadata[$key];

            if (is_bool($value) || is_int($value) || is_float($value)) {
                $clean[$key] = $value;
            } elseif (is_string($value)) {
                $clean[$key] = self::shorten($value);
            } elseif (is_array($value) && array_is_list($value)) {
                $list = [];

                foreach (array_slice($value, 0, 20) as $item) {
                    if (is_string($item) || is_int($item) || is_bool($item)) {
                        $list[] = is_string($item) ? self::shorten($item) : $item;
                    }
                }

                $clean[$key] = $list;
            }
        }

        return $clean;
    }

    private static function shorten(string $value): string {
        $value = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value));

        return mb_substr($value, 0, 200);
    }

    private static function requestId(): string {
        return self::$requestId ??= bin2hex(random_bytes(8));
    }

    private static function dayBound(string $value, string $timezone, bool $endOfDay): ?string {
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone($timezone));

        if ($day === false || $day->format('Y-m-d') !== $value) {
            return null;
        }

        if ($endOfDay) {
            $day = $day->modify('+1 day'); // exclusive upper bound
        }

        return $day->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}