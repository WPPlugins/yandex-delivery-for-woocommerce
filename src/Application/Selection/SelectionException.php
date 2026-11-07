<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Selection;

use RuntimeException;

/** Raised when a checkout selection cannot be trusted. */
final class SelectionException extends RuntimeException
{
}
