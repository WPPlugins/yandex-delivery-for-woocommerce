<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Ports;

use DateTimeImmutable;

/**
 * Deterministic time source for core policies and tests.
 */
interface Clock
{
    public function now(): DateTimeImmutable;
}
