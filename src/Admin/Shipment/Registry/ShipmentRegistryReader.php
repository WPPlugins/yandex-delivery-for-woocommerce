<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Shipment\Registry;

interface ShipmentRegistryReader
{
    public function read(ShipmentRegistryFilters $filters): ShipmentRegistryPage;

    public function find(int $orderId, int $shippingItemId): ?ShipmentRegistryRow;
}
