<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\CourierPickup\Selection;

use Yandex\Delivery\WooCommerce\Ports\P65WarehouseActivityResolver;
use Yandex\Delivery\WooCommerce\Ports\WarehouseRepository;

/** Adapts the current site-local warehouse catalogue without provider I/O. */
final class RepositoryWarehouseActivityResolver implements P65WarehouseActivityResolver
{
    /** @var WarehouseRepository */ private $warehouses;
    /** @var callable */ private $currentSiteId;

    /** @param callable $currentSiteId Returns the current site id as a string. */
    public function __construct(WarehouseRepository $warehouses, callable $currentSiteId)
    {
        $this->warehouses = $warehouses;
        $this->currentSiteId = $currentSiteId;
    }

    public function isActive(string $siteId, string $stationId): bool
    {
        $currentSiteId = (string) ($this->currentSiteId)();
        if ('' === $currentSiteId || ! hash_equals($currentSiteId, $siteId)) {
            return false;
        }
        $warehouse = $this->warehouses->find($stationId);

        return null !== $warehouse && $warehouse->isActive();
    }
}
