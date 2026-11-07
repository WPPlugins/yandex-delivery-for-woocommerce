<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Checkout\Rate;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\PackageIdentity;

/** Server-owned placeholder that lets a pickup-only instance start selection. */
final class PickupRateBootstrap
{
    /** @var PackageIdentity */ private $identity;
    /** @var string */ private $packageFingerprint;

    public function __construct(PackageIdentity $identity, string $packageFingerprint)
    {
        if ('' === trim($packageFingerprint)) {
            throw new InvalidArgumentException('Pickup bootstrap package fingerprint is required.');
        }

        $this->identity           = $identity;
        $this->packageFingerprint = $packageFingerprint;
    }

    public function getIdentity(): PackageIdentity
    {
        return $this->identity;
    }

    public function getPackageFingerprint(): string
    {
        return $this->packageFingerprint;
    }
}
