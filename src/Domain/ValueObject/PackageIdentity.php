<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\ValueObject;

use InvalidArgumentException;

/**
 * Source-of-truth identity for a selected package shipping rate.
 */
final class PackageIdentity
{
    /** @var PackageScope */
    private $scope;

    /** @var string */
    private $selectedRateId;

    public function __construct(PackageScope $scope, string $selectedRateId)
    {
        if ('' === $selectedRateId) {
            throw new InvalidArgumentException('Selected rate ID is required.');
        }

        $this->scope          = $scope;
        $this->selectedRateId = $selectedRateId;
    }

    public function getScope(): PackageScope
    {
        return $this->scope;
    }

    public function getSelectedRateId(): string
    {
        return $this->selectedRateId;
    }

    public function toKey(): string
    {
        return CanonicalKey::encode(
            [
                $this->scope->getPackageKey(),
                $this->scope->getShippingMethodInstanceId(),
                $this->selectedRateId,
            ],
        );
    }
}
