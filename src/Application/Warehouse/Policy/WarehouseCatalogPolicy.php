<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Warehouse\Policy;

use DomainException;
use Yandex\Delivery\WooCommerce\Domain\Dto\WarehouseCatalog\WarehouseCatalog;
use Yandex\Delivery\WooCommerce\Domain\Model\Warehouse;

/** Pure catalog rules used inside the repository transaction. */
final class WarehouseCatalogPolicy
{
    /** @param Warehouse[] $warehouses */
    public function state(array $warehouses): string
    {
        if ([] === $warehouses) {
            return WarehouseCatalog::EMPTY_DISABLED;
        }
        foreach ($warehouses as $warehouse) {
            if ($warehouse->isActive()) {
                return WarehouseCatalog::ENABLED;
            }
        }
        return WarehouseCatalog::DISABLED;
    }

    /** @param Warehouse[] $warehouses */
    public function promotion(array $warehouses, ?string $requestedStationId = null): Warehouse
    {
        $active = array_values(array_filter($warehouses, static function (Warehouse $warehouse): bool {
            return $warehouse->isActive();
        }));
        if (null !== $requestedStationId) {
            foreach ($active as $warehouse) {
                if ($warehouse->getPlatformStationId() === $requestedStationId) {
                    return $warehouse;
                }
            }
            throw new DomainException('The default replacement must be active in this site catalog.');
        }
        if ([] === $active) {
            throw new DomainException('A replacement is required when disabling the final active warehouse.');
        }
        usort($active, static function (Warehouse $left, Warehouse $right): int {
            return $left->getSort() === $right->getSort() ? strcmp(
                $left->getPlatformStationId(),
                $right->getPlatformStationId(),
            ) : $left->getSort() <=> $right->getSort();
        });
        return $active[0];
    }
}
