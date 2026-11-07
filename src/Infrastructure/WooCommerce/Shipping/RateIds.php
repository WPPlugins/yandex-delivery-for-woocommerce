<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Shipping;

use InvalidArgumentException;

/**
 * Stable identifiers exposed to WooCommerce and to later checkout boundaries.
 */
final class RateIds
{
    public const METHOD = 'yandex_delivery';

    public const COURIER = 'yandex_delivery_courier';
    public const PICKUP  = 'yandex_delivery_pickup';

    private function __construct()
    {
    }

    public static function courierRateId(int $instanceId): string
    {
        if (0 > $instanceId) {
            throw new InvalidArgumentException('Shipping method instance ID cannot be negative.');
        }

        return self::COURIER . ':' . $instanceId;
    }

    public static function pickupRateId(int $instanceId): string
    {
        if (0 > $instanceId) {
            throw new InvalidArgumentException('Shipping method instance ID cannot be negative.');
        }

        return self::PICKUP . ':' . $instanceId;
    }
}
