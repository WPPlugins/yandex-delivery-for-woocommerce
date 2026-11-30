<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Dto;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\MoneyRUB;

/**
 * Offer returned by the delivery API core port.
 */
final class Offer
{
    /** @var string */
    private $offerId;

    /** @var MoneyRUB|null */
    private $price;

    private ?int $expiresAt;
    /** @var array<string, array{int,int}> */
    private array $intervals;

    /** @param array<string, array{int,int}> $intervals */
    public function __construct(
        string $offerId,
        ?MoneyRUB $price = null,
        ?int $expiresAt = null,
        array $intervals = []
    ) {
        if ('' === trim($offerId)) {
            throw new InvalidArgumentException('Offer ID is required.');
        }

        $this->offerId = $offerId;
        $this->price = $price;
        $this->expiresAt = $expiresAt;
        $this->intervals = $intervals;
    }

    public function getOfferId(): string
    {
        return $this->offerId;
    }

    public function getPrice(): ?MoneyRUB
    {
        return $this->price;
    }

    public function getExpiresAt(): ?int
    {
        return $this->expiresAt;
    }

    /** @return array<string, array{int,int}> */
    public function getIntervals(): array
    {
        return $this->intervals;
    }
}
