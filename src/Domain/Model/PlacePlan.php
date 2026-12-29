<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Model;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Checkout\Package\Mapping\MappedPackage;
use Yandex\Delivery\WooCommerce\Checkout\Package\Place\EffectivePlace;

/**
 * The sole aggregate for automatically planned and subsequently edited places.
 */
final class PlacePlan
{
    /** @var EffectivePlace[] */
    private $places;

    /** @var int */
    private $totalWeightGrams;

    /**
     * @param EffectivePlace[] $places
     */
    public function __construct(MappedPackage $package, array $places)
    {
        if ([] === $places) {
            throw new InvalidArgumentException('A place plan requires at least one place.');
        }

        $allocatedQuantities = [];
        $barcodes            = [];
        $totalWeightGrams    = 0;

        foreach ($places as $place) {
            if (! $place instanceof EffectivePlace) {
                throw new InvalidArgumentException('Place plan places must be effective places.');
            }

            $barcode = $place->getBarcode();
            if (isset($barcodes[ $barcode ])) {
                throw new InvalidArgumentException('Place plan barcodes must be unique.');
            }
            $barcodes[ $barcode ] = true;

            $this->accumulateAllocations($allocatedQuantities, $place, $package);
            $totalWeightGrams += $place->getEffectiveParcel()->getWeightGrams();
        }

        $this->assertCompleteAllocation($allocatedQuantities, $package);

        $this->places            = array_values($places);
        $this->totalWeightGrams  = $totalWeightGrams;
    }

    /** @return EffectivePlace[] */
    public function getPlaces(): array
    {
        return $this->places;
    }

    public function hasSameMeasurements(self $other): bool
    {
        if (count($this->places) !== count($other->places)) {
            return false;
        }
        foreach ($this->places as $index => $place) {
            $parcel = $other->places[$index]->getEffectiveParcel();
            if ($place->getEffectiveParcel()->lineMeasurements() !== $parcel->lineMeasurements()) {
                return false;
            }
        }

        return true;
    }

    public function getTotalWeightGrams(): int
    {
        return $this->totalWeightGrams;
    }

    /**
     * @param array<int, int> $allocatedQuantities
     */
    private function accumulateAllocations(
        array &$allocatedQuantities,
        EffectivePlace $place,
        MappedPackage $package
    ): void {
        $items              = $package->getItems();
        $placeItemIndexes   = [];

        foreach ($place->getAllocations() as $allocation) {
            $itemIndex = $allocation->getItemIndex();
            if (isset($placeItemIndexes[ $itemIndex ])) {
                throw new InvalidArgumentException('A package line may be allocated at most once per place.');
            }
            $placeItemIndexes[ $itemIndex ] = true;

            if (! isset($items[ $itemIndex ]) || ! $items[ $itemIndex ]->isShippable()) {
                throw new InvalidArgumentException('Only existing shippable package lines may be allocated.');
            }

            $allocatedQuantities[ $itemIndex ] = ($allocatedQuantities[ $itemIndex ] ?? 0) + $allocation->getQuantity();
        }
    }

    /**
     * @param array<int, int> $allocatedQuantities
     */
    private function assertCompleteAllocation(array $allocatedQuantities, MappedPackage $package): void
    {
        foreach ($package->getItems() as $itemIndex => $item) {
            $allocatedQuantity = $allocatedQuantities[ $itemIndex ] ?? 0;
            if ($item->isShippable() && $item->getQuantity() !== $allocatedQuantity) {
                throw new InvalidArgumentException('Every shippable package unit must be allocated exactly once.');
            }

            if (! $item->isShippable() && 0 !== $allocatedQuantity) {
                throw new InvalidArgumentException('Non-shippable package lines cannot be allocated.');
            }
        }
    }
}
