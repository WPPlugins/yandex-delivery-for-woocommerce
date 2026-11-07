<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Quote\Response;

use Yandex\Delivery\WooCommerce\Domain\Dto\DeliveryQuote;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\MoneyRUB;

/**
 * Explicit successful outcome of a quote request.
 *
 * Failures are represented by Delivery API exceptions at the infrastructure
 * boundary, so this type can never carry a fallback or zero-price failure.
 */
final class QuoteResponse
{
    /** @var DeliveryQuote */
    private $quote;

    public function __construct(DeliveryQuote $quote)
    {
        $this->quote = $quote;
    }

    public function getQuote(): DeliveryQuote
    {
        return $this->quote;
    }

    public function getPricingTotal(): MoneyRUB
    {
        return $this->quote->getRawPrice();
    }

    public function getEstimatedDeliveryDays(): ?int
    {
        return $this->quote->getDeliveryDays();
    }
}
