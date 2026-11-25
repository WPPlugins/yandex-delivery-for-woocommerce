<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Warehouse\Context;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Domain\Dto\WarehouseContext;
use Yandex\Delivery\WooCommerce\Ports\WarehouseRepository;

/** Fail-closed source selection over one repository's site-local catalog. */
final class CatalogDeliverySourceResolver
{
    /** @var WarehouseRepository */
    private $warehouses;

    public function __construct(WarehouseRepository $warehouses)
    {
        $this->warehouses = $warehouses;
    }

    public function resolve(?string $sourceStationHint, bool $courierCollection = false): WarehouseContext
    {
        if (null === $sourceStationHint) {
            $warehouse = $this->warehouses->findDefault();
            if (null === $warehouse || ! $warehouse->isActive()) {
                throw new InvalidArgumentException('An active default delivery source is required.');
            }

            return WarehouseContext::fromWarehouse($warehouse, $courierCollection);
        }

        if (
            '' === trim($sourceStationHint)
            || trim($sourceStationHint) !== $sourceStationHint
            || 1 !== preg_match('//u', $sourceStationHint)
            || 191 < strlen($sourceStationHint)
        ) {
            throw new InvalidArgumentException('The explicit delivery source hint is malformed.');
        }

        $warehouse = $this->warehouses->find($sourceStationHint);
        if (null === $warehouse || ! $warehouse->isActive()) {
            throw new InvalidArgumentException('The explicit delivery source is unavailable in this site catalog.');
        }

        return WarehouseContext::fromWarehouse($warehouse, $courierCollection);
    }
}
