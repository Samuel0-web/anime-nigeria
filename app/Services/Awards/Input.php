<?php
declare(strict_types=1);

namespace App\Services\Awards;

/** Small, pure input normalisers shared by the Awards services. */
final class Input {
    /** Plain text: control characters removed and whitespace tidied. Invalid UTF-8 becomes ''. */
    public static function clean(string $value, bool $multiline = false): string {
        if (!mb_check_encoding($value, 'UTF-8')) {
            return '';
        }

        if ($multiline) {
            $value = str_replace(["\r\n", "\r"], "\n", $value);
            $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', ' ', $value) ?? '';
            $value = preg_replace('/[ \t]+/u', ' ', $value) ?? '';
            $value = preg_replace('/\n{3,}/u', "\n\n", $value) ?? '';

            return trim($value);
        }

        $value = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value) ?? '';

        return trim(preg_replace('/\s+/u', ' ', $value) ?? '');
    }

    /** An int (or a digit string) inside [$min, $max], otherwise null. Booleans and floats are rejected. */
    public static function intIn(mixed $value, int $min, int $max): ?int {
        if (is_string($value) && preg_match('/^\d{1,6}$/', trim($value)) === 1) {
            $value = (int) trim($value);
        }

        return is_int($value) && $value >= $min && $value <= $max ? $value : null;
    }

    /** A real calendar date as 'Y-m-d', otherwise null. */
    public static function day(mixed $value): ?string {
        if (!is_string($value)) {
            return null;
        }

        try {
            DailyWindow::parseDay(trim($value));
        } catch (\InvalidArgumentException) {
            return null;
        }

        return trim($value);
    }

    /** A strict boolean: true/false, 1/0 or '1'/'0'/'true'/'false'/'on'/'off'/'yes'/'no'. Otherwise null. */
    public static function bool(mixed $value): ?bool {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) && ($value === 0 || $value === 1)) {
            return $value === 1;
        }

        if (is_string($value)) {
            $v = strtolower(trim($value));

            if (in_array($v, ['1', 'true', 'on', 'yes'], true)) {
                return true;
            }

            if (in_array($v, ['0', 'false', 'off', 'no'], true)) {
                return false;
            }
        }

        return null;
    }

    /**
     * Only this site's own images: seeded artwork under /uploads (at most one sub-folder) or a file
     * ImageUpload('anaa') created. Never a remote URL.
     */
    public static function validImage(string $path): bool {
        $ok = preg_match('#^/uploads/(?:[A-Za-z0-9_-]{1,40}/)?[A-Za-z0-9._-]{1,150}\.(?:png|jpe?g|webp)$#i', $path) === 1
            || preg_match('#^/storage/uploads/anaa/[a-f0-9]{32}\.(?:png|jpg|webp)$#', $path) === 1;

        return $ok && !str_contains($path, '..');
    }
}