<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http;

/**
 * A successful HTTP response contained an application-level API error.
 */
final class DeliveryApiErrorException extends \Yandex\Delivery\WooCommerce\Ports\DeliveryApiErrorException
{
    public function __construct(string $endpoint, string $apiCode = 'api_error')
    {
        parent::__construct($endpoint, $apiCode);
    }
}
