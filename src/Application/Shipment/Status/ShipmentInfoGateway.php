<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Shipment\Status;

interface ShipmentInfoGateway
{
    public function poll(string $shipmentKey): ShipmentStatusData;
}
