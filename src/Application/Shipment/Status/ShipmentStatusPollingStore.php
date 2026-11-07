<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Shipment\Status;

interface ShipmentStatusPollingStore
{
    public function find(string $shipmentKey): ?ShipmentStatusPollingAttempt;

    public function save(ShipmentStatusPollingAttempt $attempt): void;
}
