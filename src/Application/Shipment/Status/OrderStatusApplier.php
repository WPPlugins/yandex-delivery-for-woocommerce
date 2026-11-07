<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Shipment\Status;

interface OrderStatusApplier
{
    /** @param mixed $decision A decision returned by StatusPolicy. */
    public function apply(string $orderId, $decision): bool;
}
