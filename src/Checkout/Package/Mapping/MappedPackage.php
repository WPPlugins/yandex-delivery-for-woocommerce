<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Checkout\Package\Mapping;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\MoneyRUB;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\Parcel;

/**
 * A WooCommerce shipping package expressed only through delivery primitives.
 *
 * Product and cart-item instances are deliberately not kept here: a mapped
 * package can safely outlive the WooCommerce request which created it.
 */
final class MappedPackage
{
    /** @var MappedItem[] */
    private $items;

    /** @var MoneyRUB */
    private $discountedTotal;

    /** @var MoneyRUB */
    private $taxTotal;

    /** @var MoneyRUB */
    private $declaredValue;

    /** @var bool */
    private $fittingRequired;

    /** @var bool */
    private $partialRefusalRequired;

    /**
     * @param MappedItem[] $items
     */
    public function __construct(
        array $items,
        bool $fittingRequired = false,
        bool $partialRefusalRequired = false
    ) {
        $discountedTotal = MoneyRUB::zero();
        $taxTotal        = MoneyRUB::zero();
        $declaredValue   = MoneyRUB::zero();

        foreach ($items as $item) {
            if (! $item instanceof MappedItem) {
                throw new InvalidArgumentException('Mapped package items must be normalized items.');
            }

            $discountedTotal = $discountedTotal->add($item->getDiscountedTotal());
            $taxTotal        = $taxTotal->add($item->getTaxTotal());

            if ($item->isShippable()) {
                $declaredValue = $declaredValue->add($item->getDiscountedTotal());
            }
        }

        $this->items           = array_values($items);
        $this->discountedTotal = $discountedTotal;
        $this->taxTotal        = $taxTotal;
        $this->declaredValue   = $declaredValue;
        $this->fittingRequired = $fittingRequired;
        $this->partialRefusalRequired = $partialRefusalRequired;
    }

    /** @return MappedItem[] */
    public function getItems(): array
    {
        return $this->items;
    }

    /**
     * The total after WooCommerce discounts, before tax.
     */
    public function getDiscountedTotal(): MoneyRUB
    {
        return $this->discountedTotal;
    }

    /**
     * Tax recorded by WooCommerce for every logical item line.
     */
    public function getTaxTotal(): MoneyRUB
    {
        return $this->taxTotal;
    }

    /**
     * The assessed physical merchandise value after discounts and before tax.
     */
    public function getDeclaredValue(): MoneyRUB
    {
        return $this->declaredValue;
    }

    /**
     * @return Parcel[] One candidate per shippable logical line with complete data.
     */
    public function getParcels(): array
    {
        $parcels = [];

        foreach ($this->items as $item) {
            $parcel = $item->getParcel();
            if (null !== $parcel) {
                $parcels[] = $parcel;
            }
        }

        return $parcels;
    }

    public function usesProductPhysicalFallback(): bool
    {
        foreach ($this->items as $item) {
            if ($item->isPhysicalFallbackApplied()) {
                return true;
            }
        }

        return false;
    }

    public function isFittingRequired(): bool
    {
        return $this->fittingRequired;
    }

    public function isPartialRefusalRequired(): bool
    {
        return $this->partialRefusalRequired;
    }
}
