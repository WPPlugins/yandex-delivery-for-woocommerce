<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Selection;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Checkout\DeliveryGroup\AggregateQuote;
use Yandex\Delivery\WooCommerce\Checkout\DeliveryGroup\DeliveryMode;
use Yandex\Delivery\WooCommerce\Domain\Model\PickupPoint;
use Yandex\Delivery\WooCommerce\Domain\Policy\PaymentDecision;

/** Complete all-leg result; its construction never represents partial success. */
final class PickupGroupSelectionResult
{
    /** @var PickupPoint */
    private $pickupPoint;

    /** @var PaymentDecision */
    private $paymentDecision;

    /** @var AggregateQuote */
    private $aggregateQuote;

    public function __construct(
        PickupPoint $pickupPoint,
        PaymentDecision $paymentDecision,
        AggregateQuote $aggregateQuote
    ) {
        if (DeliveryMode::PICKUP !== $aggregateQuote->getMode()) {
            throw new InvalidArgumentException('Pickup group selection requires a pickup aggregate quote.');
        }

        $this->pickupPoint     = $pickupPoint;
        $this->paymentDecision = $paymentDecision;
        $this->aggregateQuote  = $aggregateQuote;
    }

    public function getPickupPoint(): PickupPoint
    {
        return $this->pickupPoint;
    }

    public function getPaymentDecision(): PaymentDecision
    {
        return $this->paymentDecision;
    }

    public function getAggregateQuote(): AggregateQuote
    {
        return $this->aggregateQuote;
    }
}
