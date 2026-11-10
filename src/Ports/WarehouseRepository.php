<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Ports;

use Yandex\Delivery\WooCommerce\Domain\Model\Warehouse;
use Yandex\Delivery\WooCommerce\Domain\Dto\WarehouseCatalog\WarehouseCatalog;

/**
 * Site-local warehouse selection boundary.
 *
 * Implementations are responsible for replacing, rather than adding to, the
 * default selection so application code can rely on exactly one default.
 */
interface WarehouseRepository
{
    /** New warehouse creation is limited; synchronization may exceed this capacity. */
    public const MAX_WAREHOUSES = 20;

    public function find(string $stationId): ?Warehouse;

    public function replaceDefault(Warehouse $warehouse): void;

    public function findDefault(): ?Warehouse;

    /** @return Warehouse[] ordered by sort and station id. */
    public function list(): array;

    public function count(): int;

    public function catalog(): WarehouseCatalog;

    /** Adds a station or replaces its non-identity fields atomically. */
    public function save(Warehouse $warehouse): Warehouse;

    /** The identifier supplied by the caller must remain the station identifier. */
    public function update(string $stationId, Warehouse $warehouse): Warehouse;

    public function setDefault(string $stationId): Warehouse;

    public function deactivate(string $stationId, ?string $replacementStationId = null): void;

    /** The default warehouse and warehouses with durable order/shipment references cannot be deleted. */
    public function delete(string $stationId, ?string $replacementStationId = null): void;

    /** Removes a final non-default, unused station and deliberately leaves the catalog disabled. */
    public function deleteLastAndDisable(string $stationId): void;

    /** Deliberately disables a non-empty catalog without deleting its records. */
    public function disable(): void;

    /**
     * Reconciles a complete, unfiltered API catalog in one mutation. Local configuration wins.
     * Missing records are deleted unless referenced by an order/shipment; referenced records are deactivated.
     *
     * @param Warehouse[] $warehouses
     */
    public function synchronize(array $warehouses): void;
}
