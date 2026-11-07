<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Ports;

/** Narrow local catalogue check; it never calls the provider. */
interface P65WarehouseActivityResolver
{
    public function isActive(string $siteId, string $stationId): bool;
}
