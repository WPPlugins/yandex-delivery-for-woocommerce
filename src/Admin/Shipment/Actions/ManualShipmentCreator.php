<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Shipment\Actions;

/**
 * The existing shipment-creation lifecycle is supplied by the composition
 * root. This controller only decides whether manual creation is safe.
 */
interface ManualShipmentCreator
{
    public function create(string $shipmentKey): void;
}
