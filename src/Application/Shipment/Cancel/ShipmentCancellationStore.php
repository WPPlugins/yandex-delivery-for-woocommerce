<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Shipment\Cancel;

interface ShipmentCancellationStore
{
    public function find(string $shipmentKey): ?ShipmentCancellationRecord;

    public function save(ShipmentCancellationRecord $record): void;
}
