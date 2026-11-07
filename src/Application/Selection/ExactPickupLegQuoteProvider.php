<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Selection;

use Yandex\Delivery\WooCommerce\Checkout\DeliveryGroup\DeliveryLeg;
use Yandex\Delivery\WooCommerce\Checkout\DeliveryGroup\ExactDeliveryLegOffer;
use Yandex\Delivery\WooCommerce\Domain\Model\PickupPoint;
use Yandex\Delivery\WooCommerce\Domain\Policy\PaymentDecision;

/** Produces one fresh exact pickup offer from server-owned leg evidence. */
interface ExactPickupLegQuoteProvider
{
    public function quotePickupLeg(
        DeliveryLeg $leg,
        PickupPoint $point,
        PaymentDecision $paymentDecision
    ): ExactDeliveryLegOffer;
}
