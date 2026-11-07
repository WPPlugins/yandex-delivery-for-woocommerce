<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Ports;

use Yandex\Delivery\WooCommerce\Domain\Dto\QuoteSnapshot;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\QuoteCacheKey;

/**
 * Storage contract for quote snapshots. Raw quote callers own the cache key
 * namespace; adjusted snapshots use a separate namespace in a later task.
 */
interface QuoteCache
{
    public function get(QuoteCacheKey $key): ?QuoteSnapshot;

    public function put(QuoteCacheKey $key, QuoteSnapshot $quote): void;

    public function remove(QuoteCacheKey $key): void;
}
