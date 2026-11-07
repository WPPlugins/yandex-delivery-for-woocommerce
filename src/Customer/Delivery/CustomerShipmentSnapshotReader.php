<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Customer\Delivery;

interface CustomerShipmentSnapshotReader
{
    /**
     * @param array<int,int> $shippingItemIds
     * @return array<int,CustomerShipmentSnapshot>
     */
    public function findForOrder(int $orderId, array $shippingItemIds): array;
}
