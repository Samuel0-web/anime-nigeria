<?php
declare(strict_types=1);

namespace App\Services\Awards;

/**
 * Authorisation inside the service layer, as a second line behind the API's own role check.
 * Moderators and administrators have the same Anime Awards permissions. Banned or removed
 * accounts have none, even if a stale session still carries the role.
 */
final class Guard {
    /** @param array<string, mixed> $user */
    public static function staff(array $user): void {
        $role = (string) ($user['role'] ?? '');

        if (!in_array($role, ['admin', 'moderator'], true)
            || !empty($user['banned_at']) || !empty($user['deleted_at'])
        ) {
            throw new AwardsException('You do not have permission to manage the Anime Awards.', 403);
        }
    }
}