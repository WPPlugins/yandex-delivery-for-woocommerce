<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Secrets;

use LogicException;

/**
 * Encrypts credentials before they cross the persistence boundary.
 *
 * The component intentionally has no plaintext fallback: if neither libsodium
 * nor OpenSSL is available, a caller must not persist a credential.
 */
final class SecretCipher
{
    /** @var string */
    private $key;

    public function __construct(string $keyMaterial)
    {
        if ('' === $keyMaterial) {
            throw new LogicException('Secret encryption key material is unavailable.');
        }

        $this->key = hash('sha256', $keyMaterial, true);
    }

    public static function isAvailable(): bool
    {
        return function_exists('sodium_crypto_secretbox') || function_exists('openssl_encrypt');
    }

    /**
     * Builds the key from the WordPress installation secret.
     */
    public static function fromWordPress(): self
    {
        if (! function_exists('wp_salt')) {
            throw new LogicException('WordPress salt is unavailable for secret encryption.');
        }

        return new self((string) wp_salt('auth'));
    }

    public function encrypt(string $plaintext): string
    {
        if (function_exists('sodium_crypto_secretbox')) {
            $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $ciphertext = sodium_crypto_secretbox($plaintext, $nonce, $this->key);

            return 'sodium:v1:' . base64_encode($nonce . $ciphertext);
        }

        if (function_exists('openssl_encrypt')) {
            $iv = random_bytes(12);
            $tag = '';
            $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA, $iv, $tag);
            if (false === $ciphertext) {
                throw new LogicException('Secret encryption failed.');
            }

            return 'openssl:v1:' . base64_encode($iv . $tag . $ciphertext);
        }

        throw new LogicException('No supported secret encryption facility is available.');
    }

    public function decrypt(string $envelope): string
    {
        if (0 === strpos($envelope, 'sodium:v1:') && function_exists('sodium_crypto_secretbox_open')) {
            $payload = base64_decode(substr($envelope, 10), true);
            if (false === $payload || strlen($payload) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
                throw new LogicException('Stored secret envelope is invalid.');
            }

            $plaintext = sodium_crypto_secretbox_open(
                substr($payload, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
                substr($payload, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
                $this->key,
            );
            if (false === $plaintext) {
                throw new LogicException('Stored secret envelope cannot be decrypted.');
            }

            return $plaintext;
        }

        if (0 === strpos($envelope, 'openssl:v1:') && function_exists('openssl_decrypt')) {
            $payload = base64_decode(substr($envelope, 11), true);
            if (false === $payload || strlen($payload) < 29) {
                throw new LogicException('Stored secret envelope is invalid.');
            }

            $plaintext = openssl_decrypt(
                substr($payload, 28),
                'aes-256-gcm',
                $this->key,
                OPENSSL_RAW_DATA,
                substr($payload, 0, 12),
                substr($payload, 12, 16),
            );
            if (false === $plaintext) {
                throw new LogicException('Stored secret envelope cannot be decrypted.');
            }

            return $plaintext;
        }

        throw new LogicException('Stored secret envelope uses an unavailable encryption facility.');
    }
}
