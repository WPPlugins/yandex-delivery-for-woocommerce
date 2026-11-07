<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Dto\WarehouseCatalog\Provisioning;

use InvalidArgumentException;

/** Stores an intent fingerprint only; callers must never pass credentials here. */
final class WarehouseProvisioningRequest
{
    /** @var WarehouseProvisioningIdentity */ private $identity;
    /** @var string */ private $intentHash;

    public function __construct(WarehouseProvisioningIdentity $identity, string $intentHash)
    {
        if (! preg_match('/^[a-f0-9]{64}$/', $intentHash)) {
            throw new InvalidArgumentException('intent_hash must be a SHA-256 hex digest.');
        }
        $this->identity   = $identity;
        $this->intentHash = $intentHash;
    }

    /** @param array<string,mixed> $nonSecretIntent */
    public static function fromNonSecretIntent(WarehouseProvisioningIdentity $identity, array $nonSecretIntent): self
    {
        return new self(
            $identity,
            hash(
                'sha256',
                json_encode(self::canonicalize($nonSecretIntent), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            ),
        );
    }

    public function identity(): WarehouseProvisioningIdentity
    {
        return $this->identity;
    }
    public function intentHash(): string
    {
        return $this->intentHash;
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private static function canonicalize($value)
    {
        if (! is_array($value)) {
            return $value;
        }
        ksort($value);
        foreach ($value as $key => $item) {
            $value[$key] = self::canonicalize($item);
        }
        return $value;
    }
}
