<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Shipping;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Checkout\DeliveryGroup\CustomerDeliveryGroup;
use Yandex\Delivery\WooCommerce\Checkout\DeliveryGroup\DeliveryMode;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\PackageIdentity;

/** One unpriced courier placeholder projected onto an owner or companion leg. */
final class GroupCourierBootstrap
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

    public function __construct(
        CustomerDeliveryGroup $group,
        PackageIdentity $identity,
        string $packageFingerprint
    ) {
        if (! $group->getAvailability()->isAvailable(DeliveryMode::COURIER)) {
            throw new InvalidArgumentException('Courier bootstrap requires a courier-capable delivery group.');
        }
        if ('' === trim($packageFingerprint)) {
            throw new InvalidArgumentException('Courier bootstrap package fingerprint is required.');
        }
        $expectedRate = RateIds::courierRateId(
            (int) $identity->getScope()->getShippingMethodInstanceId(),
        );
        if (! hash_equals($expectedRate, $identity->getSelectedRateId())) {
            throw new InvalidArgumentException('Courier bootstrap identity is invalid.');
        }

        $scope  = $identity->getScope()->toKey();
        $member = false;
        foreach ($group->getLegs() as $leg) {
            if (hash_equals($scope, $leg->getScope()->toKey())) {
                if (! hash_equals($packageFingerprint, $leg->getPackage()->getFingerprint())) {
                    throw new InvalidArgumentException('Courier bootstrap package fingerprint is stale.');
                }
                $member = true;
                break;
            }
        }
        if (! $member) {
            throw new InvalidArgumentException('Courier bootstrap package is not a current delivery leg.');
        }

        $this->identity           = $identity;
        $this->packageFingerprint = $packageFingerprint;
        $this->groupFingerprint   = $group->getFingerprint();
        $this->legCount           = $group->getLegCount();
        $this->canonicalOwner     = hash_equals(
            $scope,
            $group->getCanonicalOwner()->getScope()->toKey(),
        );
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
