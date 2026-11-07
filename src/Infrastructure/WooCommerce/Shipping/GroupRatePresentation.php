<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Shipping;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Checkout\DeliveryGroup\CustomerDeliveryGroup;
use Yandex\Delivery\WooCommerce\Checkout\DeliveryGroup\DeliveryMode;
use Yandex\Delivery\WooCommerce\Domain\Dto\QuoteSnapshot;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\PackageIdentity;
use Yandex\Delivery\WooCommerce\Module\Checkout\PreparedGroupSelection;

/**
 * Server-owned projection of one complete group quote onto one Woo package.
 *
 * The canonical owner receives the aggregate customer cost. Every companion
 * keeps its exact leg quote/evidence while contributing zero to Woo totals.
 */
final class GroupRatePresentation
{
    public const ROLE_OWNER     = 'owner';
    public const ROLE_COMPANION = 'companion';

    /** @var PreparedGroupSelection */
    private $selection;

    /** @var QuoteSnapshot */
    private $legQuote;

    /** @var string */
    private $role;

    public function __construct(
        CustomerDeliveryGroup $group,
        PreparedGroupSelection $selection,
        PackageIdentity $identity
    ) {
        $selection->assertMatchesGroup($group);
        if (! hash_equals(self::rateId($selection->getMode(), $identity), $identity->getSelectedRateId())) {
            throw new InvalidArgumentException('Group rate identity does not match the selected delivery mode.');
        }

        $quote = $selection->getEvidence($identity)->getQuote();
        if (! hash_equals($identity->toKey(), $quote->getPackageIdentity()->toKey())) {
            throw new InvalidArgumentException('Group rate evidence does not match its Woo package identity.');
        }

        $ownerScope = $group->getCanonicalOwner()->getScope()->toKey();
        $scope      = $identity->getScope()->toKey();
        $member     = false;
        foreach ($group->getLegs() as $leg) {
            if (hash_equals($scope, $leg->getScope()->toKey())) {
                $member = true;
                break;
            }
        }
        if (! $member) {
            throw new InvalidArgumentException('Group rate package is not a current delivery leg.');
        }

        $this->selection = $selection;
        $this->legQuote  = $quote;
        $this->role      = hash_equals($ownerScope, $scope) ? self::ROLE_OWNER : self::ROLE_COMPANION;
    }

    public function getMode(): string
    {
        return $this->selection->getMode();
    }

    public function getGroupFingerprint(): string
    {
        return $this->selection->getGroupFingerprint();
    }

    public function getAggregateFingerprint(): string
    {
        return $this->selection->getAggregateFingerprint();
    }

    public function getLegCount(): int
    {
        return $this->selection->getLegCount();
    }

    public function getLegQuote(): QuoteSnapshot
    {
        return $this->legQuote;
    }

    public function getRole(): string
    {
        return $this->role;
    }

    public function isCanonicalOwner(): bool
    {
        return self::ROLE_OWNER === $this->role;
    }

    public function getCustomerCostMinorUnits(): int
    {
        return $this->isCanonicalOwner()
            ? $this->selection->getTotalPrice()->getMinorUnits()
            : 0;
    }

    public function getEstimatedDeliveryDays(): ?int
    {
        return $this->selection->getEstimatedDeliveryDays();
    }

    private static function rateId(string $mode, PackageIdentity $identity): string
    {
        $instanceId = (int) $identity->getScope()->getShippingMethodInstanceId();

        return DeliveryMode::COURIER === $mode
            ? RateIds::courierRateId($instanceId)
            : RateIds::pickupRateId($instanceId);
    }
}
