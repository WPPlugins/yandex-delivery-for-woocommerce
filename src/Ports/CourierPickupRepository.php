<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Ports;

use Yandex\Delivery\WooCommerce\Domain\Model\CourierPickup;
use Yandex\Delivery\WooCommerce\Domain\Model\CourierPickupState;

/** Durable uniqueness boundary for a merchant's stable pickup identity. */
interface CourierPickupRepository
{
    public function find(string $operatorRequestId): ?CourierPickup;

    public function findLatestForStation(string $stationId): ?CourierPickup;

    /**
     * Atomically creates this logical pickup or returns the one already stored.
     * Implementations must enforce uniqueness on operatorRequestId.
     */
    public function reserve(CourierPickup $pickup): CourierPickup;

    /**
     * Atomically writes the new snapshot only while the stored aggregate is in
     * the expected state. Returns false when another worker advanced it first.
     */
    public function saveIfState(CourierPickup $pickup, CourierPickupState $expectedState): bool;
}
