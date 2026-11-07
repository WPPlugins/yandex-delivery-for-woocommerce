<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Ports;

use Yandex\Delivery\WooCommerce\Checkout\DeliveryGroup\DeliveryLeg;

/** Resolves whether the current checkout payment can use postpay for one trusted leg. */
interface DeliveryLegPostpayResolver
{
    public function isPostpayEnabled(DeliveryLeg $leg): bool;
}
