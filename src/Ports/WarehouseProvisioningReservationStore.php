<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Ports;

use Yandex\Delivery\WooCommerce\Domain\Dto\WarehouseCatalog\Provisioning\WarehouseCatalogCapacity;
use Yandex\Delivery\WooCommerce\Domain\Dto\WarehouseCatalog\Provisioning\WarehouseProvisioningReservation;
use Yandex\Delivery\WooCommerce\Domain\Dto\WarehouseCatalog\Provisioning\WarehouseProvisioningReservationResult;
use Yandex\Delivery\WooCommerce\Domain\Dto\WarehouseCatalog\Provisioning\WarehouseProvisioningRequest;
use Yandex\Delivery\WooCommerce\Domain\Model\Warehouse;

/**
 * Site-local, durable capacity handshake. Each mutating method is an owner CAS
 * performed beneath the same warehouse-catalog lock and DB transaction.
 */
interface WarehouseProvisioningReservationStore
{
    public function capacity(): WarehouseCatalogCapacity;
    public function reserve(
        WarehouseProvisioningRequest $request,
        int $leaseSeconds
    ): WarehouseProvisioningReservationResult;
    public function beginExecution(string $reservationId, string $ownerToken): ?WarehouseProvisioningReservation;
    public function release(string $reservationId, string $ownerToken): bool;
    public function markUnknown(string $reservationId, string $ownerToken): bool;
    public function claimReconciliation(string $reservationId, string $ownerToken): ?WarehouseProvisioningReservation;
    public function markRetryReady(string $reservationId, string $ownerToken): bool;
    public function beginRetry(string $reservationId, string $ownerToken): ?WarehouseProvisioningReservation;
    public function materialize(
        string $reservationId,
        string $ownerToken,
        string $phase,
        Warehouse $warehouse
    ): WarehouseProvisioningReservationResult;
    public function matchingReservation(Warehouse $warehouse): ?WarehouseProvisioningReservation;
}
