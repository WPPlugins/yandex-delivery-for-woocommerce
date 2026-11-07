<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http;

use Yandex\Delivery\WooCommerce\Ports\DeliveryApiException as PortDeliveryApiException;

/**
 * Base exception for failures while talking to the Delivery API.
 *
 * The exception deliberately stores only the endpoint path. A full URL can
 * contain credentials when a caller accidentally passes a malformed URL.
 */
abstract class DeliveryApiException extends PortDeliveryApiException
{
}
