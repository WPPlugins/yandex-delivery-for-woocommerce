<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Ports;

/** Narrow boundary for technical failures that are safe to expose to operators. */
interface ErrorLogger
{
    /** @param array<string, mixed> $context */
    public function error(string $code, array $context = []): void;
}
