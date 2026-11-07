<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Concurrency;

/**
 * Cross-worker lock held for the lifetime of a callback, not for a wall-clock
 * lease. Production implementations must release ownership on connection or
 * worker death so a crashed callback cannot leave permanent capacity behind.
 */
interface SharedCallbackLock
{
    public function acquire(string $key): bool;

    public function release(string $key): void;
}
