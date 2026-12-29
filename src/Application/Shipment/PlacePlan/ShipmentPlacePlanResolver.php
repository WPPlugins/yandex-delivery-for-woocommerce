<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Shipment\PlacePlan;

use Yandex\Delivery\WooCommerce\Checkout\Package\Mapping\MappedPackage;
use Yandex\Delivery\WooCommerce\Domain\Model\PlacePlan;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\Parcel;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\ShipmentKey;
use Yandex\Delivery\WooCommerce\Ports\PlacePlanRepository;

/**
 * Resolves the aggregate used by shipment creation. The existing request
 * builder remains responsible for checkout/order/package drift protection.
 */
final class ShipmentPlacePlanResolver
{
    /** @var PlacePlanRepository */
    private $repository;

    public function __construct(PlacePlanRepository $repository)
    {
        $this->repository = $repository;
    }

    public function clearManualPlan(ShipmentKey $shipmentKey): void
    {
        $this->repository->delete($shipmentKey);
    }

    public function resolve(ShipmentKey $shipmentKey, MappedPackage $package, PlacePlan $automaticPlan): PlacePlan
    {
        return $this->repository->find($shipmentKey, $package) ?: $automaticPlan;
    }

    /**
     * @return Parcel[]
     */
    public function resolveParcels(ShipmentKey $shipmentKey, MappedPackage $package, PlacePlan $automaticPlan): array
    {
        $parcels = [];
        foreach ($this->resolve($shipmentKey, $package, $automaticPlan)->getPlaces() as $place) {
            $parcels[] = $place->getEffectiveParcel();
        }

        return $parcels;
    }
}
