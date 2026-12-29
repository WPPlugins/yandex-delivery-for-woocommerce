<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Ports;

use Yandex\Delivery\WooCommerce\Checkout\Package\Mapping\MappedPackage;
use Yandex\Delivery\WooCommerce\Domain\Model\PlacePlan;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\ShipmentKey;

/**
 * Stores the manual place-plan override associated with one shipment.
 */
interface PlacePlanRepository
{
    /**
     * A persisted representation is only useful with the package it was built
     * for: implementations must reconstitute and validate the aggregate against
     * the supplied current package before returning it.
     */
    public function find(ShipmentKey $shipmentKey, MappedPackage $package): ?PlacePlan;

    /**
     * Saves a complete, already validated aggregate as the shipment override.
     */
    public function save(ShipmentKey $shipmentKey, PlacePlan $placePlan): void;

    public function delete(ShipmentKey $shipmentKey): void;
}
