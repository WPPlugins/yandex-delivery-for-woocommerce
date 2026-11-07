<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http;

/**
 * Central factory for the three public Delivery API failure categories.
 */
final class DeliveryApiErrorMapper
{
    public static function transport(string $endpoint, string $code = 'transport_error'): DeliveryApiTransportException
    {
        return new DeliveryApiTransportException($endpoint, $code);
    }

    public static function http(string $endpoint, int $statusCode): DeliveryApiHttpException
    {
        return new DeliveryApiHttpException($endpoint, $statusCode);
    }

    public static function api(string $endpoint, string $code = 'api_error'): DeliveryApiErrorException
    {
        return new DeliveryApiErrorException($endpoint, $code);
    }
}
