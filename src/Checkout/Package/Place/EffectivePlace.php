<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Checkout\Package\Place;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Domain\Model\PlaceAllocation;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\Parcel;

/**
 * A place's source parcel, chosen effective parcel, and line allocations.
 */
final class EffectivePlace
{
    /** @var string */
    private $barcode;

    /** @var Parcel|null */
    private $originalParcel;

    /** @var Parcel */
    private $effectiveParcel;

    /** @var PlaceAllocation[] */
    private $allocations;

    /**
     * @param PlaceAllocation[] $allocations
     */
    public function __construct(string $barcode, ?Parcel $originalParcel, Parcel $effectiveParcel, array $allocations)
    {
        if ('' === trim($barcode) || [] === $allocations) {
            throw new InvalidArgumentException('An effective place requires a barcode and allocation.');
        }

        foreach ($allocations as $allocation) {
            if (! $allocation instanceof PlaceAllocation) {
                throw new InvalidArgumentException('Effective place allocations must be place allocations.');
            }
        }

        $this->barcode         = $barcode;
        $this->originalParcel  = $originalParcel;
        $this->effectiveParcel = $effectiveParcel;
        $this->allocations     = array_values($allocations);
    }

    public function getBarcode(): string
    {
        return $this->barcode;
    }

    public function getOriginalParcel(): ?Parcel
    {
        return $this->originalParcel;
    }

    public function getEffectiveParcel(): Parcel
    {
        return $this->effectiveParcel;
    }

    /** @return PlaceAllocation[] */
    public function getAllocations(): array
    {
        return $this->allocations;
    }
}
