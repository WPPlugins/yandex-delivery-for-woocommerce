<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\CourierPickup\ReadModel;

interface PickupMembershipReader
{
    public function find(string $siteId, int $orderId, int $shippingItemId): ?PickupMembership;
}
