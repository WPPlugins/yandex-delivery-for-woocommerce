<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Checkout\Policy;

use InvalidArgumentException;
use OverflowException;
use Yandex\Delivery\WooCommerce\Domain\Policy\PaymentDecision;
use Yandex\Delivery\WooCommerce\Domain\Policy\PricingPolicy;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\MoneyRUB;

/**
 * Applies one selected shipping-method instance to a provider offer.
 */
final class CheckoutOfferPolicy
{
    /** @var CheckoutInstanceSettings */
    private $settings;

    /** @var PaymentMethodMapping */
    private $paymentMethods;

    public function __construct(CheckoutInstanceSettings $settings, ?PaymentMethodMapping $paymentMethods = null)
    {
        $this->settings = $settings;
        $this->paymentMethods = $paymentMethods ?? new PaymentMethodMapping();
    }

    /**
     * @param string[] $knownOnlineGatewayIds
     */
    public function evaluate(
        MoneyRUB $rawProviderPrice,
        MoneyRUB $packageMerchandiseTotal,
        ?int $providerDeliveryDays,
        ?string $selectedGatewayId,
        array $knownOnlineGatewayIds,
        ?PaymentDecision $forcedPaymentDecision = null
    ): CheckoutOffer {
        if (
            null !== $forcedPaymentDecision
            && PaymentDecision::CARD_ON_RECEIPT === $forcedPaymentDecision->getValue()
            && ! $this->settings->isPostpayEnabled()
        ) {
            throw new InvalidArgumentException('Postpay cannot be forced for a disabled shipping-method instance.');
        }
        $freeShippingApplied = $this->isFreeShippingApplied($packageMerchandiseTotal);
        $pricing = (new PricingPolicy(
            $this->settings->getPercentageMarkupBasisPoints(),
            $this->settings->getFixedMarkupMinorUnits(),
            $this->settings->getRoundingStepMinorUnits(),
            $this->settings->getRoundingMode(),
            $this->settings->getMinimumPriceMinorUnits(),
            $this->settings->getMaximumPriceMinorUnits(),
        ))->calculate($rawProviderPrice, $freeShippingApplied);

        return new CheckoutOffer(
            $pricing->getPrice(),
            $this->adjustedDeliveryDays($providerDeliveryDays),
            $forcedPaymentDecision ?? $this->paymentDecision($selectedGatewayId, $knownOnlineGatewayIds),
            $this->settings,
            $freeShippingApplied,
            $pricing,
        );
    }

    private function isFreeShippingApplied(MoneyRUB $packageMerchandiseTotal): bool
    {
        return $this->settings->isFreeShippingEnabled()
            && $packageMerchandiseTotal->getMinorUnits()
                >= $this->settings->getFreeShippingThresholdMinorUnits();
    }

    private function adjustedDeliveryDays(?int $providerDeliveryDays): ?int
    {
        if (null === $providerDeliveryDays) {
            return null;
        }
        if (0 > $providerDeliveryDays) {
            throw new InvalidArgumentException('Provider delivery days cannot be negative.');
        }

        return self::safeAdd(
            $providerDeliveryDays,
            $this->settings->getDeliveryDaysOffset(),
        );
    }

    /** @param string[] $knownOnlineGatewayIds */
    private function paymentDecision(?string $selectedGatewayId, array $knownOnlineGatewayIds): PaymentDecision
    {
        if (! $this->settings->isPostpayEnabled()) {
            return new PaymentDecision(PaymentDecision::PREPAID);
        }

        foreach ($knownOnlineGatewayIds as $gatewayId) {
            if (! is_string($gatewayId) || '' === trim($gatewayId)) {
                throw new InvalidArgumentException('Known online gateway IDs must be non-empty strings.');
            }
        }

        return $this->paymentMethods->decide($selectedGatewayId, $this->settings);
    }

    private static function safeAdd(int $left, int $right): int
    {
        if ($left > PHP_INT_MAX - $right) {
            throw new OverflowException('Checkout offer integer arithmetic overflow.');
        }

        return $left + $right;
    }
}
