<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Ports;

/**
 * Cross-worker lock contract for one business entity.
 */
interface Lock
{
    public function acquire(string $key, int $ttlSeconds): bool;

    public function release(string $key): void;
}
