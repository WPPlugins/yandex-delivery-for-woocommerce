<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Security\RateLimit;

use DateTimeImmutable;
use InvalidArgumentException;
use Throwable;
use Yandex\Delivery\WooCommerce\Ports\Clock;
use Yandex\Delivery\WooCommerce\Ports\Lock;

/**
 * Fixed-window limiter for public point and quote entry points.
 *
 * Each request consumes one shared lease slot for every caller dimension
 * (account, session, and IP).  Thus a caller cannot evade the policy by
 * changing only one identifier.  If storage is unavailable or contested, the
 * request is denied; the limiter never treats such a failure as permission.
 */
final class PublicRequestLimiter
{
    /** @var Lock */
    private $lock;

    /** @var Clock */
    private $clock;

    /** @var int */
    private $maxRequestsPerWindow;

    /** @var int */
    private $windowSeconds;

    public function __construct(Lock $lock, Clock $clock, int $maxRequestsPerWindow = 10, int $windowSeconds = 60)
    {
        if ($maxRequestsPerWindow < 1 || $windowSeconds < 1) {
            throw new InvalidArgumentException('Rate-limit capacity and window must be positive.');
        }

        $this->lock                 = $lock;
        $this->clock                = $clock;
        $this->maxRequestsPerWindow = $maxRequestsPerWindow;
        $this->windowSeconds        = $windowSeconds;
    }

    public function assertPointAllowed(PublicRequestIdentity $identity): void
    {
        $this->assertAllowed('point', $identity);
    }

    public function assertQuoteAllowed(PublicRequestIdentity $identity): void
    {
        $this->assertAllowed('quote', $identity);
    }

    public function assertAllowed(string $operation, PublicRequestIdentity $identity): void
    {
        if (trim($operation) === '') {
            throw new InvalidArgumentException('A public operation name is required.');
        }

        $now    = $this->clock->now();
        $window = $this->windowNumber($now);
        $ttl    = $this->secondsUntilNextWindow($now);

        foreach ($identity->dimensions() as $dimension => $value) {
            if (! $this->consumeDimension($operation, $dimension, $value, $window, $ttl)) {
                throw new RateLimitExceeded('The public request rate limit has been reached.');
            }
        }
    }

    private function consumeDimension(string $operation, string $dimension, string $value, int $window, int $ttl): bool
    {
        for ($slot = 1; $slot <= $this->maxRequestsPerWindow; $slot++) {
            $key = 'public-rate:' . hash(
                'sha256',
                $operation . "\0" . $dimension . "\0" . $value . "\0" . $window . "\0" . $slot,
            );

            try {
                if ($this->lock->acquire($key, $ttl)) {
                    return true;
                }
            } catch (Throwable $exception) {
                throw new RateLimitUnavailable(
                    'Rate-limit storage is unavailable; denying the request.',
                    0,
                    $exception, // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception cause, not rendered output.
                );
            }
        }

        return false;
    }

    private function windowNumber(DateTimeImmutable $now): int
    {
        return (int) floor($now->getTimestamp() / $this->windowSeconds);
    }

    private function secondsUntilNextWindow(DateTimeImmutable $now): int
    {
        $remainder = $now->getTimestamp() % $this->windowSeconds;

        return $this->windowSeconds - $remainder;
    }
}
