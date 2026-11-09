<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Warehouse\Dropoff;

use Yandex\Delivery\WooCommerce\Domain\Dto\PickupPoint\PickupPointPage;
use Yandex\Delivery\WooCommerce\Domain\Dto\PickupPoint\PickupPointSearchQuery;
use Yandex\Delivery\WooCommerce\Domain\Model\PickupPoint;
use Yandex\Delivery\WooCommerce\Ports\PickupPointApi;

/**
 * Server-owned merchant search. The checkout search contract must not be
 * reused here because merchant drop-off availability is mandatory.
 */
final class MerchantDropoffSearch
{
    /** @var PickupPointApi */
    private $pickupPoints;

    public function __construct(PickupPointApi $pickupPoints)
    {
        $this->pickupPoints = $pickupPoints;
    }

    public function search(int $geoId): PickupPointPage
    {
        return new PickupPointPage(array_values(array_filter(
            $this->pickupPoints->search(PickupPointSearchQuery::inCityForDropoff($geoId))->getPoints(),
            static function (PickupPoint $point): bool {
                return $point->isMerchantDropoffEligible();
            },
        )));
    }
}
