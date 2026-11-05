<?php
namespace App\Security;

use App\Core\Config;

/**
 * Encrypts stored credentials with APP_KEY (libsodium XChaCha20-Poly1305).
 * The context string is authenticated together with the data, so a value encrypted for one
 * setting cannot be moved to another. Fails closed: without a valid key it throws a generic
 * exception that never mentions the key or the value.
 */
final class SecretBox {
    private const PREFIX = 'v1:';
    private string $key;

    public function __construct(?string $encodedKey = null) {
        $encoded = trim($encodedKey ?? (string) Config::get('APP_KEY', ''));

        if (str_starts_with($encoded, 'base64:')) {
            $encoded = substr($encoded, 7);
        }

        $key = $encoded === '' ? false : base64_decode($encoded, true);

        if (!function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_encrypt')
            || !is_string($key)
            || strlen($key) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES
        ) {
            throw new \RuntimeException('Secret encryption is not configured.');
        }

        $this->key = $key;
    }

    public static function make(): self {
        return new self();
    }

    /** True when APP_KEY is present and valid. */
    public static function isConfigured(): bool {
        try {
            new self();
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /** Keyed hash (HMAC-SHA256, hex) with a per-context key. Useless to an attacker without APP_KEY. */
    public function mac(string $data, string $context): string {
        return hash_hmac('sha256', $data, hash_hmac('sha256', $context, $this->key, true));
    }

    public function encrypt(string $plain, string $context): string {
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $cipher = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plain, $context, $nonce, $this->key);

        return self::PREFIX . base64_encode($nonce . $cipher);
    }

    public function decrypt(string $payload, string $context): string {
        $fail = static fn (): \RuntimeException => new \RuntimeException('Unable to read the stored secret.');

        if (!str_starts_with($payload, self::PREFIX)) {
            throw $fail();
        }

        $raw = base64_decode(substr($payload, strlen(self::PREFIX)), true);
        $nonceLength = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;

        if ($raw === false || strlen($raw) <= $nonceLength) {
            throw $fail();
        }

        $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
            substr($raw, $nonceLength), $context, substr($raw, 0, $nonceLength), $this->key
        );

        if ($plain === false) {
            throw $fail();
        }

        return $plain;
    }
}