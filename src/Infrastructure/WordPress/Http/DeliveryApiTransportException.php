<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http;

/**
 * A request could not reach the Delivery API or the response was unusable.
 */
final class DeliveryApiTransportException extends \Yandex\Delivery\WooCommerce\Ports\DeliveryApiTransportException
{
    public function __construct(string $endpoint, string $errorCode = 'transport_error')
    {
        parent::__construct($endpoint, $errorCode);
    }
}
