<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Ports;

interface RequestCounter
{
    /** Consume one request in the given window. Return false when its quota is exhausted. */
    public function consume(string $key, int $limit, int $expiresAt): bool;
}
