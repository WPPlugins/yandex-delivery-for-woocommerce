<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Shipment\PlacePlan;

use Yandex\Delivery\WooCommerce\Application\PlacePlan\Manual\ManualPlacePlanFactory;
use Yandex\Delivery\WooCommerce\Checkout\Package\Mapping\MappedPackage;
use Yandex\Delivery\WooCommerce\Domain\Model\PlacePlan;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\ShipmentKey;
use Yandex\Delivery\WooCommerce\Ports\PlacePlanRepository;

/**
 * Application boundary for the shipment-place editor.
 */
final class PlacePlanEditor
{
    /** @var PlacePlanRepository */
    private $repository;

    /** @var ManualPlacePlanFactory */
    private $factory;

    public function __construct(PlacePlanRepository $repository, ?ManualPlacePlanFactory $factory = null)
    {
        $this->repository = $repository;
        $this->factory    = $factory ?: new ManualPlacePlanFactory();
    }

    /**
     * Validation always precedes persistence, so an invalid edit cannot replace
     * a valid manual override.
     *
     * @param array<int, array{
     *     barcode: string,
     *     parcel: array{length_mm: int|string, width_mm: int|string, height_mm: int|string, weight_g: int|string},
     *     allocations: array<int, array{item_index: int|string, quantity: int|string}>
     * }> $places
     */
    public function save(ShipmentKey $shipmentKey, MappedPackage $package, array $places): PlacePlan
    {
        $placePlan = $this->factory->create($package, $places);
        $this->repository->save($shipmentKey, $placePlan);

        return $placePlan;
    }

    public function load(ShipmentKey $shipmentKey, MappedPackage $package): ?PlacePlan
    {
        return $this->repository->find($shipmentKey, $package);
    }
}
