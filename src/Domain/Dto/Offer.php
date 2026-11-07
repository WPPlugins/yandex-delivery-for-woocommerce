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

    public function __construct(string $offerId, ?MoneyRUB $price = null)
    {
        if ('' === trim($offerId)) {
            throw new InvalidArgumentException('Offer ID is required.');
        }

        $this->offerId = $offerId;
        $this->price   = $price;
    }

    public function getOfferId(): string
    {
        return $this->offerId;
    }

    public function getPrice(): ?MoneyRUB
    {
        return $this->price;
    }
}
