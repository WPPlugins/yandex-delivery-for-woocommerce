<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Checkout\Point\Endpoint;

use RuntimeException;

/** A point exists but is not usable for the server-owned requested operation. */
final class PickupPointSelectionException extends RuntimeException
{
}
