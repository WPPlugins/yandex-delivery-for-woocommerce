<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Checkout\Package\Mapping;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\MoneyRUB;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\Parcel;

/**
 * A single, unexpanded WooCommerce cart line.
 */
final class MappedItem
{
    /** @var string */
    private $sku;

    /** @var string */
    private $name;

    /** @var string */
    private $productType;

    /** @var int */
    private $quantity;

    /** @var MoneyRUB */
    private $discountedTotal;

    /** @var MoneyRUB */
    private $taxTotal;

    /** @var bool */
    private $shippable;

    /** @var Parcel|null */
    private $parcel;

    /** @var bool */
    private $physicalFallbackApplied;

    /** @var array<string,string> Measurements present before an incomplete parcel was rejected. */
    private $presentMeasurements;

    /** @param array<string,string> $presentMeasurements */
    public function __construct(
        string $sku,
        string $name,
        string $productType,
        int $quantity,
        MoneyRUB $discountedTotal,
        MoneyRUB $taxTotal,
        bool $shippable,
        ?Parcel $parcel,
        bool $physicalFallbackApplied = false,
        array $presentMeasurements = []
    ) {
        if (0 >= $quantity || '' === trim($name)) {
            throw new InvalidArgumentException('Mapped item name and quantity are required.');
        }

        if (! $shippable && null !== $parcel) {
            throw new InvalidArgumentException('Only shippable items can have a parcel.');
        }
        if ($physicalFallbackApplied && (! $shippable || null === $parcel)) {
            throw new InvalidArgumentException('Physical fallback requires a shippable item parcel.');
        }

        $this->sku             = $sku;
        $this->name            = $name;
        $this->productType     = $productType;
        $this->quantity        = $quantity;
        $this->discountedTotal = $discountedTotal;
        $this->taxTotal        = $taxTotal;
        $this->shippable       = $shippable;
        $this->parcel          = $parcel;
        $this->physicalFallbackApplied = $physicalFallbackApplied;
        $this->presentMeasurements = $presentMeasurements;
    }

    public function getSku(): string
    {
        return $this->sku;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getProductType(): string
    {
        return $this->productType;
    }

    public function getQuantity(): int
    {
        return $this->quantity;
    }

    public function getDiscountedTotal(): MoneyRUB
    {
        return $this->discountedTotal;
    }

    public function getTaxTotal(): MoneyRUB
    {
        return $this->taxTotal;
    }

    public function isShippable(): bool
    {
        return $this->shippable;
    }

    /**
     * A null parcel deliberately means that dimensions or weight need T321's
     * place-planning policy; no fallback is chosen while mapping Woo data.
     */
    public function getParcel(): ?Parcel
    {
        return $this->parcel;
    }

    public function isPhysicalFallbackApplied(): bool
    {
        return $this->physicalFallbackApplied;
    }

    /** @return array<string,string> Explicit normalized measurements available on an incomplete product. */
    public function getPresentMeasurements(): array
    {
        return $this->presentMeasurements;
    }
}
