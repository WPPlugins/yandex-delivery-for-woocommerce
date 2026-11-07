<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Warehouse\Manage;

/** Finds durable order or shipment evidence that prevents local deletion. */
interface WarehouseReferenceLookup
{
    public function isReferenced(string $stationId): bool;
}
