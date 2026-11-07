<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Checkout\Security;

use RuntimeException;

/**
 * Raised when WooCommerce has not established a trusted checkout context.
 */
final class CheckoutTrustException extends RuntimeException
{
}
