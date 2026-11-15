<?php
declare(strict_types=1);

namespace App\Services\Awards;

/**
 * A rule failure that should reach the member of staff as a normal API error (validation,
 * conflict, not found, forbidden). Thrown inside a transaction it rolls the work back; Result::run()
 * turns it into the response shape the admin APIs already use. Anything else is a real fault and
 * propagates so the API layer logs it as a 500.
 */
final class AwardsException extends \RuntimeException {
    /**
     * @param array<string, string> $errors field => message
     * @param array<string, mixed> $data extra keys merged into the failure result (a checklist, the next opening time)
     */
    public function __construct(string $message, private int $statusCode = 422, private array $errors = [],
        private array $data = []
    ) {
        parent::__construct($message);
    }

    public function statusCode(): int {
        return $this->statusCode;
    }

    /** @return array<string, string> */
    public function errors(): array {
        return $this->errors;
    }

    /** @return array<string, mixed> */
    public function data(): array {
        return $this->data;
    }
}