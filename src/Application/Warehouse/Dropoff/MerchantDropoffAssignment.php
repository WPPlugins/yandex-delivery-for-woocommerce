<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Warehouse\Dropoff;

use Yandex\Delivery\WooCommerce\Domain\Model\PickupPoint;
use Yandex\Delivery\WooCommerce\Domain\Model\Warehouse;
use Yandex\Delivery\WooCommerce\Ports\PickupPointApi;
use Yandex\Delivery\WooCommerce\Ports\WarehouseDropoffAssignmentRepository;

/**
 * Assigns an operational point to one explicit warehouse.
 *
 * Point IDs supplied by an admin browser are never trusted as an assignment:
 * the provider lookup establishes both identity and merchant eligibility.
 */
final class MerchantDropoffAssignment
{
    /** @var PickupPointApi */
    private $pickupPoints;
    /** @var WarehouseDropoffAssignmentRepository */
    private $warehouses;

    public function __construct(
        PickupPointApi $pickupPoints,
        WarehouseDropoffAssignmentRepository $warehouses
    ) {
        $this->pickupPoints = $pickupPoints;
        $this->warehouses   = $warehouses;
    }

    public function assign(string $stationId, string $pickupPointId): Warehouse
    {
        $warehouse = $this->warehouse($stationId);
        $point = $this->resolvePoint($pickupPointId);

        return $this->save($stationId, $warehouse, $point->getId());
    }

    public function resolvePoint(string $pickupPointId): PickupPoint
    {
        if ('' === trim($pickupPointId)) {
            throw new MerchantDropoffException('A pickup point is required for merchant dropoff.');
        }
        $point = $this->pickupPoints->findById($pickupPointId);
        if ($pickupPointId !== $point->getId() || ! $point->isMerchantDropoffEligible()) {
            throw new MerchantDropoffException('The pickup point is unavailable for merchant dropoff.');
        }

        return $point;
    }

    public function reset(string $stationId): Warehouse
    {
        return $this->save($stationId, $this->warehouse($stationId), null);
    }

    public function resetExpected(string $stationId, string $expectedPointId): Warehouse
    {
        $warehouse = $this->warehouse($stationId);
        if (
            null === $warehouse->getDropoffPointId()
            || ! hash_equals($expectedPointId, $warehouse->getDropoffPointId())
        ) {
            throw new MerchantDropoffException('The warehouse drop-off assignment changed concurrently.');
        }

        return $this->save($stationId, $warehouse, null);
    }

    private function warehouse(string $stationId): Warehouse
    {
        if ('' === trim($stationId)) {
            throw new MerchantDropoffException('A warehouse station ID is required.');
        }

        $warehouse = $this->warehouses->find($stationId);
        if (null === $warehouse || $stationId !== $warehouse->getPlatformStationId()) {
            throw new MerchantDropoffException('The requested warehouse does not exist.');
        }

        return $warehouse;
    }

    private function save(string $stationId, Warehouse $warehouse, ?string $pickupPointId): Warehouse
    {
        $saved = $this->warehouses->compareAndSetDropoff(
            $stationId,
            $warehouse->getDropoffPointId(),
            $pickupPointId,
        );

        if ($stationId !== $saved->getPlatformStationId()) {
            throw new MerchantDropoffException('The warehouse assignment could not be saved.');
        }

        return $saved;
    }
}
