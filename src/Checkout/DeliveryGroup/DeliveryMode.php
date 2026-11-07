<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Checkout\DeliveryGroup;

use InvalidArgumentException;

/** Customer-owned delivery modes supported by one delivery group. */
final class DeliveryMode
{
    public const COURIER = 'courier';
    public const PICKUP  = 'pickup';

    /** @return string[] */
    public static function all(): array
    {
        return [ self::COURIER, self::PICKUP ];
    }

    public static function assertValid(string $mode): void
    {
        if (! in_array($mode, self::all(), true)) {
            throw new InvalidArgumentException('Delivery group mode is invalid.');
        }
    }
}
