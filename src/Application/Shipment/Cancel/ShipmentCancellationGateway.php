<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Shipment\Cancel;

interface ShipmentCancellationGateway
{
    public function cancel(string $shipmentKey): ShipmentCancellationResult;
}
