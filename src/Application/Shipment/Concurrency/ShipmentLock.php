<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Shipment\Concurrency;

use Yandex\Delivery\WooCommerce\Domain\ValueObject\ShipmentKey;
use Yandex\Delivery\WooCommerce\Ports\Lock;

/**
 * Shipment-scoped adapter over the shared cross-worker lock port.
 */
final class ShipmentLock
{
    /** @var Lock */
    private $lock;

    /** @var int */
    private $ttlSeconds;

    public function __construct(Lock $lock, int $ttlSeconds)
    {
        if ($ttlSeconds < 1) {
            throw new \InvalidArgumentException('A positive shipment lock lease duration is required.');
        }

        $this->lock       = $lock;
        $this->ttlSeconds = $ttlSeconds;
    }

    public function acquire(ShipmentKey $shipmentKey): bool
    {
        return $this->lock->acquire($this->key($shipmentKey), $this->ttlSeconds);
    }

    public function release(ShipmentKey $shipmentKey): void
    {
        $this->lock->release($this->key($shipmentKey));
    }

    public function key(ShipmentKey $shipmentKey): string
    {
        return 'yandex-delivery-shipment:' . $shipmentKey->toKey();
    }
}
