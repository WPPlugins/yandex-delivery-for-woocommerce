<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\Shipment\Execution;

use RuntimeException;

/**
 * An adapter may throw this only when it can prove that it made no provider
 * request. This is the sole failure that may reopen the local claim for retry.
 */
final class ProviderFailureBeforeSend extends RuntimeException
{
}
