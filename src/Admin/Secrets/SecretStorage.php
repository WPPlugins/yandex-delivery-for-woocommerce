<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Secrets;

/**
 * Persistence boundary for encrypted secret envelopes.
 *
 * Implementations must never return or store a plaintext credential.
 */
interface SecretStorage
{
    /**
     * @return array<string, string> An identifier-to-encrypted-envelope map.
     */
    public function read(): array;

    /**
     * @param array<string, string> $encryptedSecrets
     */
    public function write(array $encryptedSecrets): void;
}
