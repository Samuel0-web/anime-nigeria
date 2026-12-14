<?php
declare(strict_types=1);

namespace App\Services\Anca;

use App\Services\Awards\AwardsException;

/**
 * Who may do what in ANCA. Explicit on purpose: a moderator never inherits an administrator capability.
 * Later stages add: nominees.confirm (admin, moderator), results.* and winners.* (admin only), and so on.
 */
final class AncaAccess {
    public const SETUP = 'setup'; // editions, periods, categories, starting nominations
    public const VIEW = 'view';   // read-only admin screens

    private const ROLES = [
        self::SETUP => ['admin'],
        self::VIEW => ['admin', 'moderator'],
    ];

    /** @param array<string, mixed> $user */
    public static function allows(array $user, string $capability): bool {
        $role = (string) ($user['role'] ?? '');

        return empty($user['banned_at']) && empty($user['deleted_at'])
            && in_array($role, self::ROLES[$capability] ?? [], true);
    }

    /** @param array<string, mixed> $user */
    public static function require(array $user, string $capability): void {
        if (!self::allows($user, $capability)) {
            throw new AwardsException('You do not have permission to do this in the Community Awards.', 403);
        }
    }
}