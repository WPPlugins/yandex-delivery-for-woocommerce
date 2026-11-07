<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Selection;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Checkout\DeliveryGroup\CustomerDeliveryGroup;
use Yandex\Delivery\WooCommerce\Checkout\DeliveryGroup\DeliveryMode;
use Yandex\Delivery\WooCommerce\Domain\Dto\PickupPoint\PickupPointSearchQuery;
use Yandex\Delivery\WooCommerce\Domain\Policy\PaymentDecision;
use Yandex\Delivery\WooCommerce\Ports\DeliveryLegPostpayResolver;

/** Applies the strictest payment capability shared by every group leg. */
final class PickupGroupPaymentPolicy
{
    public function decide(
        CustomerDeliveryGroup $group,
        DeliveryLegPostpayResolver $postpay
    ): PaymentDecision {
        if (! $group->getAvailability()->isAvailable(DeliveryMode::PICKUP)) {
            throw new InvalidArgumentException('Pickup is unavailable for the complete delivery group.');
        }

        foreach ($group->getLegs() as $leg) {
            if (! $postpay->isPostpayEnabled($leg)) {
                return new PaymentDecision(PaymentDecision::PREPAID);
            }
        }

        return new PaymentDecision(PaymentDecision::CARD_ON_RECEIPT);
    }

    public function searchMethod(PaymentDecision $decision): string
    {
        return PaymentDecision::CARD_ON_RECEIPT === $decision->getValue()
            ? PickupPointSearchQuery::PAYMENT_CARD_ON_RECEIPT
            : PickupPointSearchQuery::PAYMENT_ALREADY_PAID;
    }
}
