<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Security\RateLimit;

use RuntimeException;

class RateLimitExceeded extends RuntimeException
{
}
