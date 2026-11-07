<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Shipment\Registry;

use DateTimeImmutable;
use Yandex\Delivery\WooCommerce\Admin\Shipment\Actions\ShipmentActionResult;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\ShipmentKey;

/** Narrow delegation boundary for registry row actions. */
interface ShipmentRegistryActionGateway
{
    /** @param mixed $nonce */
    public function retry(ShipmentKey $shipmentKey, $nonce, DateTimeImmutable $now): ShipmentActionResult;

    /** @param mixed $nonce */
    public function cancel(ShipmentKey $shipmentKey, $nonce, DateTimeImmutable $now): ShipmentActionResult;

    /** @param mixed $nonce */
    public function refresh(ShipmentKey $shipmentKey, $nonce, DateTimeImmutable $now): ShipmentActionResult;
}
