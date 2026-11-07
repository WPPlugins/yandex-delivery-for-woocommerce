<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Concurrency;

use RuntimeException;

final class QuoteConcurrencyLimitExceeded extends RuntimeException
{
}
