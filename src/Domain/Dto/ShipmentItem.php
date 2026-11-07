<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Dto;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\MoneyRUB;

final class ShipmentItem
{
    /** @var string */
    private $name;

    /** @var string */
    private $article;

    /** @var int */
    private $count;

    /** @var MoneyRUB */
    private $unitPrice;

    /** @var MoneyRUB */
    private $assessedUnitPrice;

    /** @var string */
    private $placeBarcode;

    /** @var bool */
    private $fitting;

    public function __construct(
        string $name,
        string $article,
        int $count,
        MoneyRUB $unitPrice,
        MoneyRUB $assessedUnitPrice,
        string $placeBarcode,
        bool $fitting = false
    ) {
        if ('' === trim($name) || '' === trim($article) || '' === trim($placeBarcode) || 0 >= $count) {
            throw new InvalidArgumentException('Shipment item is invalid.');
        }

        $this->name              = $name;
        $this->article           = $article;
        $this->count             = $count;
        $this->unitPrice         = $unitPrice;
        $this->assessedUnitPrice = $assessedUnitPrice;
        $this->placeBarcode      = $placeBarcode;
        $this->fitting           = $fitting;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getArticle(): string
    {
        return $this->article;
    }

    public function getCount(): int
    {
        return $this->count;
    }

    public function getUnitPrice(): MoneyRUB
    {
        return $this->unitPrice;
    }

    public function getAssessedUnitPrice(): MoneyRUB
    {
        return $this->assessedUnitPrice;
    }

    public function getPlaceBarcode(): string
    {
        return $this->placeBarcode;
    }

    public function isFittingRequired(): bool
    {
        return $this->fitting;
    }
}
