<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Selection;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Checkout\DeliveryGroup\AggregateQuotePolicy;
use Yandex\Delivery\WooCommerce\Checkout\DeliveryGroup\CustomerDeliveryGroup;
use Yandex\Delivery\WooCommerce\Checkout\DeliveryGroup\DeliveryMode;
use Yandex\Delivery\WooCommerce\Ports\Clock;
use Yandex\Delivery\WooCommerce\Ports\DeliveryLegPostpayResolver;
use Yandex\Delivery\WooCommerce\Ports\PickupPointApi;

/** Confirms one point only after a fresh exact pickup quote succeeds for every leg. */
final class PickupGroupSelectionUseCase
{
    /** @var PickupPointApi */
    private $pickupPoints;

    /** @var ExactPickupLegQuoteProvider */
    private $quotes;

    /** @var DeliveryLegPostpayResolver */
    private $postpay;

    /** @var PickupGroupPaymentPolicy */
    private $payments;

    /** @var AggregateQuotePolicy */
    private $aggregates;

    /** @var Clock */
    private $clock;

    public function __construct(
        PickupPointApi $pickupPoints,
        ExactPickupLegQuoteProvider $quotes,
        DeliveryLegPostpayResolver $postpay,
        PickupGroupPaymentPolicy $payments,
        AggregateQuotePolicy $aggregates,
        Clock $clock
    ) {
        $this->pickupPoints = $pickupPoints;
        $this->quotes       = $quotes;
        $this->postpay      = $postpay;
        $this->payments     = $payments;
        $this->aggregates   = $aggregates;
        $this->clock        = $clock;
    }

    public function select(
        CustomerDeliveryGroup $group,
        string $pickupPointId
    ): PickupGroupSelectionResult {
        if ('' === trim($pickupPointId)) {
            throw new InvalidArgumentException('A pickup point ID is required for group selection.');
        }

        $payment = $this->payments->decide($group, $this->postpay);
        $point   = $this->pickupPoints->findById($pickupPointId);
        if (! hash_equals($pickupPointId, $point->getId()) || ! $point->isCustomerSelectable()) {
            throw new SelectionException('The pickup point is unavailable for the delivery group.');
        }

        $offers = [];
        foreach ($group->getLegs() as $leg) {
            $offer = $this->quotes->quotePickupLeg($leg, $point, $payment);
            if ($offer->getQuote()->isExpiredAt($this->clock->now())) {
                throw new SelectionException('An exact pickup quote is stale.');
            }
            $offers[] = $offer;
        }

        return new PickupGroupSelectionResult(
            $point,
            $payment,
            $this->aggregates->aggregate($group, DeliveryMode::PICKUP, $offers),
        );
    }
}
