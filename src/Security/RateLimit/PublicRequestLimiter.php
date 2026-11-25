<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Security\RateLimit;

use InvalidArgumentException;
use Throwable;
use Yandex\Delivery\WooCommerce\Ports\Clock;
use Yandex\Delivery\WooCommerce\Ports\RequestCounter;

final class PublicRequestLimiter
{
    /** @var RequestCounter */
    private $counter;

    /** @var Clock */
    private $clock;

    /** @var int */
    private $maxRequestsPerWindow;

    /** @var int */
    private $windowSeconds;

    public function __construct(
        RequestCounter $counter,
        Clock $clock,
        int $maxRequestsPerWindow = 10,
        int $windowSeconds = 60
    ) {
        if ($maxRequestsPerWindow < 1 || $windowSeconds < 1) {
            throw new InvalidArgumentException('Rate-limit capacity and window must be positive.');
        }

        $this->counter              = $counter;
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

        $now = $this->clock->now()->getTimestamp();
        $expiresAt = $now - ($now % $this->windowSeconds) + $this->windowSeconds;
        $dimensions = 'point' === $operation ? $identity->pickupCustomer() : $identity->dimensions();
        foreach ($dimensions as $dimension => $value) {
            $key = 'ydwc_' . hash('sha256', $operation . "\0" . $dimension . "\0" . $value);
            try {
                $allowed = $this->counter->consume($key, $this->maxRequestsPerWindow, $expiresAt);
            } catch (Throwable $exception) {
                throw new RateLimitUnavailable(
                    'Rate-limit storage is unavailable; denying the request.',
                    0,
                    $exception, // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception cause, not rendered output.
                );
            }
            if (! $allowed) {
                throw new RateLimitExceeded('The public request rate limit has been reached.');
            }
        }
    }
}
