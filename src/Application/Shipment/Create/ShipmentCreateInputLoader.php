<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Shipment\Create;

use Yandex\Delivery\WooCommerce\Domain\Dto\CreateShipmentRequest;

/**
 * Loads the complete, previously validated input for an asynchronous worker.
 */
interface ShipmentCreateInputLoader
{
    public function load(string $shipmentKey, string $correlationId): CreateShipmentRequest;
}
