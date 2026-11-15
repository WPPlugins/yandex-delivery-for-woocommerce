<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Checkout\Package\Input;

use InvalidArgumentException;

/** Expected while the customer is still entering the delivery address. */
final class IncompleteCheckoutAddress extends InvalidArgumentException
{
}
