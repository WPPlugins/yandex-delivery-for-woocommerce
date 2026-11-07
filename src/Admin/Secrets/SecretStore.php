<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Secrets;

use InvalidArgumentException;

/**
 * Owner of the credential boundary.
 *
 * This service receives plaintext only from an authorized server-side caller,
 * encrypts it before persistence and is the sole API that can reveal it back
 * to such a caller. UI presenters must use has() instead of reveal().
 */
final class SecretStore
{
    /** Canonical encrypted credential used by every Yandex Delivery API client. */
    public const DELIVERY_API_TOKEN = 'delivery.token';
    /** @var SecretStorage */
    private $storage;

    /** @var SecretCipher */
    private $cipher;

    public function __construct(SecretStorage $storage, SecretCipher $cipher)
    {
        $this->storage = $storage;
        $this->cipher  = $cipher;
    }

    public function has(string $name): bool
    {
        $secrets = $this->storage->read();

        return isset($secrets[ $this->identifier($name) ]);
    }

    /**
     * Reveal a credential to a server-side consumer. Never pass this value to a
     * presenter, REST response, JavaScript payload, or diagnostic context.
     */
    public function reveal(string $name): ?string
    {
        $secrets = $this->storage->read();
        $key = $this->identifier($name);
        if (! isset($secrets[ $key ])) {
            return null;
        }

        return $this->cipher->decrypt($secrets[ $key ]);
    }

    /**
     * Persist a non-empty replacement. Empty form inputs must be handled by the
     * field presenter and never reach this method as an accidental overwrite.
     */
    public function replace(string $name, string $secret): void
    {
        if ('' === $secret) {
            throw new InvalidArgumentException('A replacement secret must not be empty.');
        }

        $secrets = $this->storage->read();
        $secrets[ $this->identifier($name) ] = $this->cipher->encrypt($secret);
        $this->storage->write($secrets);
    }

    public function remove(string $name): void
    {
        $secrets = $this->storage->read();
        $key = $this->identifier($name);
        if (! isset($secrets[ $key ])) {
            return;
        }

        unset($secrets[ $key ]);
        $this->storage->write($secrets);
    }

    private function identifier(string $name): string
    {
        if (! preg_match('/^[a-z][a-z0-9_.-]*$/', $name)) {
            throw new InvalidArgumentException('Secret identifier is invalid.');
        }

        return $name;
    }
}
