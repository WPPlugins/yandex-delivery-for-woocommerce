<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Quote\Cache;

use Yandex\Delivery\WooCommerce\Domain\Dto\QuoteSnapshot;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\QuoteCacheKey;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Concurrency\QuoteConcurrencyGuard;
use Yandex\Delivery\WooCommerce\Ports\QuoteCache;

/**
 * Read-through cache for carrier-provided, unadjusted quote snapshots.
 *
 * The second lookup inside the slot prevents concurrent misses from issuing
 * duplicate carrier requests. A failed fetch is deliberately never cached.
 */
final class RawQuoteCache
{
    /** @var QuoteCache */
    private $cache;

    /** @var QuoteConcurrencyGuard */
    private $concurrencyGuard;

    public function __construct(QuoteCache $cache, QuoteConcurrencyGuard $concurrencyGuard)
    {
        $this->cache            = $cache;
        $this->concurrencyGuard = $concurrencyGuard;
    }

    public function getOrFetch(
        QuoteCacheKey $key,
        callable $fetch,
        ?QuoteConcurrencyGuard $sameKeyGuard = null
    ): QuoteSnapshot {
        $cached = $this->cache->get($key);
        if (null !== $cached) {
            return $cached;
        }

        $load = function () use ($key, $fetch): QuoteSnapshot {
            return $this->concurrencyGuard->withSlot(
                function () use ($key, $fetch): QuoteSnapshot {
                    $cached = $this->cache->get($key);
                    if (null !== $cached) {
                        return $cached;
                    }

                    $quote = call_user_func($fetch);
                    if (! $quote instanceof QuoteSnapshot) {
                        throw new \UnexpectedValueException('Raw quote fetch must return a quote snapshot.');
                    }

                    $this->cache->put($key, $quote);

                    return $quote;
                },
            );
        };

        return null === $sameKeyGuard ? $load() : $sameKeyGuard->withSlot($load);
    }

    public function invalidate(QuoteCacheKey $key): void
    {
        $this->cache->remove($key);
    }
}
