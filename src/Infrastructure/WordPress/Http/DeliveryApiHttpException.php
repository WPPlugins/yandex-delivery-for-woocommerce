<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http;

/**
 * The API returned a non-success HTTP status.
 */
final class DeliveryApiHttpException extends \Yandex\Delivery\WooCommerce\Ports\DeliveryApiHttpException
{
    public function __construct(string $endpoint, int $statusCode)
    {
        parent::__construct($endpoint, $statusCode);
    }
}
