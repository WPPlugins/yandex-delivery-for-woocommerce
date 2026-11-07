<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\ValueObject;

use InvalidArgumentException;

/**
 * Stable package scope before a concrete shipping rate is selected.
 */
final class PackageScope
{
    /** @var string */
    private $packageKey;

    /** @var string */
    private $shippingMethodInstanceId;

    public function __construct(string $packageKey, string $shippingMethodInstanceId)
    {
        if ('' === $packageKey || '' === $shippingMethodInstanceId) {
            throw new InvalidArgumentException('Package key and shipping method instance ID are required.');
        }

        $this->packageKey               = $packageKey;
        $this->shippingMethodInstanceId = $shippingMethodInstanceId;
    }

    public function getPackageKey(): string
    {
        return $this->packageKey;
    }

    public function getShippingMethodInstanceId(): string
    {
        return $this->shippingMethodInstanceId;
    }

    public function toKey(): string
    {
        return CanonicalKey::encode(
            [
                $this->packageKey,
                $this->shippingMethodInstanceId,
            ],
        );
    }
}
