<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Ports;

use Yandex\Delivery\WooCommerce\Domain\Dto\CourierPickup\PickupComposition;
use Yandex\Delivery\WooCommerce\Domain\Model\CourierPickup;

/** Atomic persistence boundary for server-owned pickup compositions. */
interface CourierPickupCompositionRepository extends CourierPickupRepository
{
    /**
     * Reserves all active claims or resolves the byte-identical winner for the
     * same operator identity. Any mismatch or competing claim fails closed.
     */
    public function reserveComposition(CourierPickup $pickup, PickupComposition $composition): CourierPickup;
}
