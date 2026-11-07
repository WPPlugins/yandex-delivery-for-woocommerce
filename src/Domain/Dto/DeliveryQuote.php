<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Dto;

use DateTimeImmutable;
use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\MoneyRUB;

/**
 * Raw quote returned by the delivery API adapter.
 */
final class DeliveryQuote
{
    /** @var string */
    private $quoteId;

    /** @var string */
    private $rateId;

    /** @var MoneyRUB */
    private $rawPrice;

    /** @var DateTimeImmutable */
    private $expiresAt;

    /** @var int|null */
    private $deliveryDays;

    public function __construct(
        string $quoteId,
        string $rateId,
        MoneyRUB $rawPrice,
        DateTimeImmutable $expiresAt,
        ?int $deliveryDays = null
    ) {
        if ('' === $quoteId || '' === $rateId) {
            throw new InvalidArgumentException('Delivery quote and rate IDs are required.');
        }
        if (null !== $deliveryDays && 0 > $deliveryDays) {
            throw new InvalidArgumentException('Delivery estimate cannot be negative.');
        }

        $this->quoteId      = $quoteId;
        $this->rateId       = $rateId;
        $this->rawPrice     = $rawPrice;
        $this->expiresAt    = $expiresAt;
        $this->deliveryDays = $deliveryDays;
    }

    /**
     * Builds the internal quote identity required by WooCommerce from a wire
     * response that only guarantees pricing_total.
     */
    public static function fromPricingTotal(
        MoneyRUB $rawPrice,
        string $identitySeed,
        DateTimeImmutable $expiresAt,
        ?int $deliveryDays = null
    ): self {
        $identity = hash('sha256', $identitySeed);

        return new self(
            'internal-' . substr($identity, 0, 32),
            'pricing-' . substr($identity, 32, 32),
            $rawPrice,
            $expiresAt,
            $deliveryDays,
        );
    }

    public function getQuoteId(): string
    {
        return $this->quoteId;
    }

    public function getRateId(): string
    {
        return $this->rateId;
    }

    public function getRawPrice(): MoneyRUB
    {
        return $this->rawPrice;
    }

    public function getExpiresAt(): DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function getDeliveryDays(): ?int
    {
        return $this->deliveryDays;
    }
}
