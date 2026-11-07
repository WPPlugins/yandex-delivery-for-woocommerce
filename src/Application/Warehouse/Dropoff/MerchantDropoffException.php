<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Warehouse\Dropoff;

use DomainException;

/** A safe, business-level failure while managing a warehouse drop-off point. */
final class MerchantDropoffException extends DomainException
{
}
