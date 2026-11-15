<?php
declare(strict_types=1);

namespace App\Services\Awards;

/**
 * The response shape the admin APIs expect: ['success' => true, ...data] or
 * ['success' => false, 'status' => int, 'message' => string, 'errors' => field => message, ...data].
 */
final class Result {
    /** @param array<string, mixed> $data */
    public static function ok(array $data = [], ?string $message = null): array {
        return ['success' => true] + ($message !== null ? ['message' => $message] : []) + $data;
    }

    /**
     * @param array<string, string> $errors
     * @param array<string, mixed> $data extra keys placed beside the standard ones
     */
    public static function fail(string $message, int $status = 422, array $errors = [], array $data = []): array {
        $result = ['success' => false, 'status' => $status, 'message' => $message];

        if ($errors !== []) {
            $result['errors'] = $errors;
        }

        return $result + $data;
    }

    /** Runs $work and converts an AwardsException into a failure result. */
    public static function run(callable $work): array {
        try {
            return $work();
        } catch (AwardsException $e) {
            return self::fail($e->getMessage(), $e->statusCode(), $e->errors(), $e->data());
        }
    }
}