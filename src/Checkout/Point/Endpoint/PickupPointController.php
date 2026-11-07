<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Checkout\Point\Endpoint;

use Yandex\Delivery\WooCommerce\Domain\Dto\PickupPoint\PickupPointPage;
use Yandex\Delivery\WooCommerce\Domain\Dto\PickupPoint\PickupPointSearchQuery;
use Yandex\Delivery\WooCommerce\Domain\Model\PickupPoint;
use Yandex\Delivery\WooCommerce\Ports\PickupPointApi;
use Yandex\Delivery\WooCommerce\Security\RateLimit\PublicRequestIdentity;
use Yandex\Delivery\WooCommerce\Security\RateLimit\PublicRequestLimiter;

/** Public typed read boundary. Provider access and dropoff decisions remain server-side. */
final class PickupPointController
{
    /** @var PickupPointApi */ private $api;
    /** @var PublicRequestLimiter */ private $limiter;

    public function __construct(PickupPointApi $api, PublicRequestLimiter $limiter)
    {
        $this->api = $api;
        $this->limiter = $limiter;
    }

    /** Customer results intentionally exclude operational warehouses. */
    public function search(PickupPointSearchQuery $query, PublicRequestIdentity $identity): PickupPointPage
    {
        $this->limiter->assertPointAllowed($identity);
        return new PickupPointPage($this->api->search($query)->customerSelectablePoints());
    }

    /** Exact lookup for customer pickup; warehouses are never customer-selectable. */
    public function findById(string $pickupPointId, PublicRequestIdentity $identity): PickupPoint
    {
        $this->limiter->assertPointAllowed($identity);
        $point = $this->api->findById($pickupPointId);
        if (! $point->isCustomerSelectable()) {
            throw new PickupPointSelectionException('The pickup point is unavailable for customer selection.');
        }

        return $point;
    }

    /** Merchant dropoff is a separate server-owned decision, never a public filter. */
    public function findMerchantDropoffById(string $pickupPointId, PublicRequestIdentity $identity): PickupPoint
    {
        $this->limiter->assertPointAllowed($identity);
        $point = $this->api->findById($pickupPointId);
        if (! $point->isMerchantDropoffEligible()) {
            throw new PickupPointSelectionException('The pickup point is unavailable for merchant dropoff.');
        }

        return $point;
    }
}
