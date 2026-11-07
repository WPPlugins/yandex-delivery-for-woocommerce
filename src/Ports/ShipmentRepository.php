<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Ports;

use Yandex\Delivery\WooCommerce\Domain\Model\Shipment;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\ShipmentKey;

/**
 * Persistence contract for package-scoped shipment aggregates.
 */
interface ShipmentRepository
{
    public function find(ShipmentKey $key): ?Shipment;

    /**
     * Atomically persists the aggregate snapshot, its execution timeline, and
     * recovery evidence. Implementations must roll back all of those values
     * together on a persistence failure.
     */
    public function save(Shipment $shipment): void;

    /** @return Shipment[] */
    public function findActiveBatch(int $limit): array;
}
