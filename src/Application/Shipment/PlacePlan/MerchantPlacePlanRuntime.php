<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Shipment\PlacePlan;

use Yandex\Delivery\WooCommerce\Admin\Shipment\PlacePlan\PlacePlanEditor;
use Yandex\Delivery\WooCommerce\Checkout\Package\Mapping\MappedPackage;
use Yandex\Delivery\WooCommerce\Domain\Model\PlacePlan;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\ShipmentKey;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Shipment\Handoff\ShipmentInputRuntime;

/**
 * Typed merchant boundary for the one persisted manual place-plan per shipment.
 *
 * Package reconstruction normally belongs to ShipmentInputRuntime, which owns
 * the durable selected-package evidence. Before shipment creation, merchant
 * composition may instead pass the package from its validated prepared
 * evidence. This class deliberately exposes neither source nor the repository.
 */
final class MerchantPlacePlanRuntime
{
    /** @var ShipmentInputRuntime */
    private $shipmentInputs;

    /** @var PlacePlanEditor */
    private $editor;

    /** @var ShipmentPlacePlanResolver */
    private $resolver;

    public function __construct(
        ShipmentInputRuntime $shipmentInputs,
        PlacePlanEditor $editor,
        ShipmentPlacePlanResolver $resolver
    ) {
        $this->shipmentInputs = $shipmentInputs;
        $this->editor         = $editor;
        $this->resolver       = $resolver;
    }

    public function load(ShipmentKey $shipmentKey, ?MappedPackage $preparedPackage = null): ?PlacePlan
    {
        $package = $preparedPackage ?? $this->shipmentInputs->loadMappedPackage($shipmentKey);

        return $this->editor->load($shipmentKey, $package);
    }

    /**
     * @param array<int, array{
     *     barcode: string,
     *     parcel: array{length_mm: int|string, width_mm: int|string, height_mm: int|string, weight_g: int|string},
     *     allocations: array<int, array{item_index: int|string, quantity: int|string}>
     * }> $places
     */
    public function save(ShipmentKey $shipmentKey, array $places): PlacePlan
    {
        $package = $this->shipmentInputs->loadMappedPackage($shipmentKey, true);
        $manual  = $this->editor->save($shipmentKey, $package, $places);

        // Keep the editor and shipment resolver on the same accepted repository
        // path, so the stored manual plan is what subsequent shipment work sees.
        return $this->resolver->resolve($shipmentKey, $package, $manual);
    }
}
