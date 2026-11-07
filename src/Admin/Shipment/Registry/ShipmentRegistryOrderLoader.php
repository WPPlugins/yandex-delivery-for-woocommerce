<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Shipment\Registry;

interface ShipmentRegistryOrderLoader
{
    /**
     * @param int[] $orderIds
     * @return array<int,ShipmentRegistryOrderSummary>
     */
    public function load(array $orderIds): array;
}
