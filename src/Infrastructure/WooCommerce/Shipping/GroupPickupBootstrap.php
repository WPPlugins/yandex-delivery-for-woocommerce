<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Shipping;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Checkout\DeliveryGroup\CustomerDeliveryGroup;
use Yandex\Delivery\WooCommerce\Checkout\DeliveryGroup\DeliveryMode;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\PackageIdentity;
use Yandex\Delivery\WooCommerce\Module\Checkout\PreparedGroupSelection;

/** One unpriced pickup placeholder projected onto an owner or companion leg. */
final class GroupPickupBootstrap
{
    /** @var PackageIdentity */
    private $identity;

    /** @var string */
    private $packageFingerprint;

    /** @var string */
    private $groupFingerprint;

    /** @var int */
    private $legCount;

    /** @var bool */
    private $canonicalOwner;
    /** @var int|null */
    private $estimateMinorUnits;

    public function __construct(
        CustomerDeliveryGroup $group,
        PackageIdentity $identity,
        string $packageFingerprint,
        ?PreparedGroupSelection $estimate = null
    ) {
        if (! $group->getAvailability()->isAvailable(DeliveryMode::PICKUP)) {
            throw new InvalidArgumentException('Pickup bootstrap requires a pickup-capable delivery group.');
        }
        if ('' === trim($packageFingerprint)) {
            throw new InvalidArgumentException('Pickup bootstrap package fingerprint is required.');
        }
        $expectedRate = RateIds::pickupRateId(
            (int) $identity->getScope()->getShippingMethodInstanceId(),
        );
        if (! hash_equals($expectedRate, $identity->getSelectedRateId())) {
            throw new InvalidArgumentException('Pickup bootstrap identity is invalid.');
        }

        $scope  = $identity->getScope()->toKey();
        $member = false;
        foreach ($group->getLegs() as $leg) {
            if (hash_equals($scope, $leg->getScope()->toKey())) {
                if (! hash_equals($packageFingerprint, $leg->getPackage()->getFingerprint())) {
                    throw new InvalidArgumentException('Pickup bootstrap package fingerprint is stale.');
                }
                $member = true;
                break;
            }
        }
        if (! $member) {
            throw new InvalidArgumentException('Pickup bootstrap package is not a current delivery leg.');
        }

        $this->identity           = $identity;
        $this->packageFingerprint = $packageFingerprint;
        $this->groupFingerprint   = $group->getFingerprint();
        $this->legCount           = $group->getLegCount();
        $this->canonicalOwner     = hash_equals(
            $scope,
            $group->getCanonicalOwner()->getScope()->toKey(),
        );
        if (null !== $estimate) {
            $estimate->assertMatchesGroup($group);
            if (DeliveryMode::PICKUP !== $estimate->getMode()) {
                throw new InvalidArgumentException('Pickup estimate requires a pickup quote.');
            }
        }
        $this->estimateMinorUnits = null === $estimate ? null : $estimate->getTotalPrice()->getMinorUnits();
    }

    public function getEstimateMinorUnits(): ?int
    {
        return $this->estimateMinorUnits;
    }

    public function getIdentity(): PackageIdentity
    {
        return $this->identity;
    }

    public function getPackageFingerprint(): string
    {
        return $this->packageFingerprint;
    }

    public function getGroupFingerprint(): string
    {
        return $this->groupFingerprint;
    }

    public function getLegCount(): int
    {
        return $this->legCount;
    }

    public function isCanonicalOwner(): bool
    {
        return $this->canonicalOwner;
    }
}
