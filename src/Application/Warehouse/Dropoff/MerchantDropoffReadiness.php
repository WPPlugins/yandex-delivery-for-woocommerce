<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Warehouse\Dropoff;

use Throwable;
use Yandex\Delivery\WooCommerce\Ports\DeliveryApiErrorException;
use Yandex\Delivery\WooCommerce\Ports\PickupPointApi;
use Yandex\Delivery\WooCommerce\Ports\WarehouseDropoffAssignmentRepository;

/** Revalidates one assignment without clearing it on ambiguous provider failure. */
final class MerchantDropoffReadiness
{
    /** @var PickupPointApi */ private $pickupPoints;
    /** @var WarehouseDropoffAssignmentRepository */ private $warehouses;
    /** @var MerchantDropoffAssignment */ private $assignment;

    public function __construct(
        PickupPointApi $pickupPoints,
        WarehouseDropoffAssignmentRepository $warehouses,
        MerchantDropoffAssignment $assignment
    ) {
        $this->pickupPoints = $pickupPoints;
        $this->warehouses = $warehouses;
        $this->assignment = $assignment;
    }

    public function revalidate(string $stationId): MerchantDropoffReadinessResult
    {
        $warehouse = $this->warehouse($stationId);
        $pointId = $warehouse->getDropoffPointId();
        if (null === $pointId) {
            return new MerchantDropoffReadinessResult(
                MerchantDropoffReadinessResult::UNASSIGNED,
                $warehouse,
            );
        }

        try {
            $point = $this->pickupPoints->findById($pointId);
        } catch (DeliveryApiErrorException $exception) {
            if ('pickup_point_id_mismatch' === $exception->getApiCode()) {
                return $this->clearProvenStale($stationId, $pointId, $warehouse);
            }

            return new MerchantDropoffReadinessResult(
                MerchantDropoffReadinessResult::TEMPORARY_FAILURE,
                $warehouse,
            );
        } catch (Throwable $exception) {
            return new MerchantDropoffReadinessResult(
                MerchantDropoffReadinessResult::TEMPORARY_FAILURE,
                $warehouse,
            );
        }

        if (! hash_equals($pointId, $point->getId()) || ! $point->isMerchantDropoffEligible()) {
            return $this->clearProvenStale($stationId, $pointId, $warehouse);
        }

        return new MerchantDropoffReadinessResult(MerchantDropoffReadinessResult::READY, $warehouse);
    }

    private function warehouse(string $stationId): \Yandex\Delivery\WooCommerce\Domain\Model\Warehouse
    {
        if ('' === trim($stationId)) {
            throw new MerchantDropoffException('A warehouse station ID is required.');
        }
        $warehouse = $this->warehouses->find($stationId);
        if (null === $warehouse || ! hash_equals($stationId, $warehouse->getPlatformStationId())) {
            throw new MerchantDropoffException('The requested warehouse does not exist.');
        }

        return $warehouse;
    }

    private function clearProvenStale(
        string $stationId,
        string $pointId,
        \Yandex\Delivery\WooCommerce\Domain\Model\Warehouse $original
    ): MerchantDropoffReadinessResult {
        try {
            $cleared = $this->assignment->resetExpected($stationId, $pointId);
        } catch (Throwable $exception) {
            return new MerchantDropoffReadinessResult(
                MerchantDropoffReadinessResult::TEMPORARY_FAILURE,
                $original,
            );
        }

        return new MerchantDropoffReadinessResult(
            MerchantDropoffReadinessResult::STALE_RESET,
            $cleared,
        );
    }
}
