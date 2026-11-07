<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\ActionScheduler\Core;

use RuntimeException;

/** A retryable result: another request owns a live scheduling claim. */
final class ActionSchedulingInProgressException extends RuntimeException
{
}
