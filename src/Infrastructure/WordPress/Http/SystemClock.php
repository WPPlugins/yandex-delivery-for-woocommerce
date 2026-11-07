<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http;

use DateTimeImmutable;
use Yandex\Delivery\WooCommerce\Ports\Clock;

/** Production clock used only to apply the configured quote cache policy. */
final class SystemClock implements Clock
{
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now');
    }
}
