<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Cache;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Domain\Dto\QuoteSnapshot;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\QuoteCacheKey;
use Yandex\Delivery\WooCommerce\Ports\QuoteCache;

/** WordPress transient-backed storage for the isolated raw-quote namespace. */
final class WordPressQuoteCache implements QuoteCache
{
    private const MAX_TTL_SECONDS = 900;

    /** @var int */
    private $ttl;

    public function __construct(int $ttl = 300)
    {
        if ($ttl < 1 || $ttl > self::MAX_TTL_SECONDS) {
            throw new InvalidArgumentException('Raw quote cache TTL must be between 1 and 900 seconds.');
        }

        $this->ttl = $ttl;
    }

    public function get(QuoteCacheKey $key): ?QuoteSnapshot
    {
        $value = get_transient($this->storageKey($key));

        return $value instanceof QuoteSnapshot ? $value : null;
    }

    public function put(QuoteCacheKey $key, QuoteSnapshot $quote): void
    {
        set_transient($this->storageKey($key), $quote, $this->ttl);
    }

    public function remove(QuoteCacheKey $key): void
    {
        delete_transient($this->storageKey($key));
    }

    private function storageKey(QuoteCacheKey $key): string
    {
        return 'ydwc_raw_quote_' . hash('sha256', $key->getValue());
    }
}
