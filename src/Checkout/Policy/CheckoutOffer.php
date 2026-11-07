<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Checkout\Policy;

use Yandex\Delivery\WooCommerce\Domain\Policy\PaymentDecision;
use Yandex\Delivery\WooCommerce\Domain\Policy\PricingDecision;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\MoneyRUB;

/**
 * Immutable result of applying one selected instance to one provider offer.
 */
final class CheckoutOffer
{
    /** @var MoneyRUB */
    private $preTaxDeliveryPrice;

    /** @var int|null */
    private $adjustedDeliveryDays;

    /** @var PaymentDecision */
    private $paymentDecision;

    /** @var CheckoutInstanceSettings */
    private $settings;

    /** @var bool */
    private $freeShippingApplied;

    /** @var PricingDecision */
    private $pricingDecision;

    public function __construct(
        MoneyRUB $preTaxDeliveryPrice,
        ?int $adjustedDeliveryDays,
        PaymentDecision $paymentDecision,
        CheckoutInstanceSettings $settings,
        bool $freeShippingApplied,
        PricingDecision $pricingDecision
    ) {
        $this->preTaxDeliveryPrice = $preTaxDeliveryPrice;
        $this->adjustedDeliveryDays = $adjustedDeliveryDays;
        $this->paymentDecision = $paymentDecision;
        $this->settings = $settings;
        $this->freeShippingApplied = $freeShippingApplied;
        $this->pricingDecision = $pricingDecision;
    }

    public function getPreTaxDeliveryPrice(): MoneyRUB
    {
        return $this->preTaxDeliveryPrice;
    }

    public function getAdjustedDeliveryDays(): ?int
    {
        return $this->adjustedDeliveryDays;
    }

    public function getPaymentDecision(): PaymentDecision
    {
        return $this->paymentDecision;
    }

    public function isCourierEnabled(): bool
    {
        return $this->settings->isCourierEnabled();
    }

    public function isPickupEnabled(): bool
    {
        return $this->settings->isPickupEnabled();
    }

    public function isMapEnabled(): bool
    {
        return $this->settings->isMapEnabled();
    }

    public function arePickupFiltersEnabled(): bool
    {
        return $this->settings->arePickupFiltersEnabled();
    }

    public function isPostpayEnabled(): bool
    {
        return $this->settings->isPostpayEnabled();
    }

    public function isFreeShippingEnabled(): bool
    {
        return $this->settings->isFreeShippingEnabled();
    }

    public function isFreeShippingApplied(): bool
    {
        return $this->freeShippingApplied;
    }

    public function getSettingsRevision(): string
    {
        return $this->settings->getRevision();
    }

    /** @return array<string, bool|int|string> */
    public function getPricingEvidence(): array
    {
        return $this->pricingDecision->toEvidence();
    }
}
