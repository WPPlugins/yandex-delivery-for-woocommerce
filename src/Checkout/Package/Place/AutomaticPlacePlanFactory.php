<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Checkout\Package\Place;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Checkout\Package\Mapping\MappedPackage;
use Yandex\Delivery\WooCommerce\Domain\Model\PlaceAllocation;
use Yandex\Delivery\WooCommerce\Domain\Model\PlacePlan;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\Parcel;

/**
 * Produces one stable, editable place plan from a normalized Woo package.
 */
final class AutomaticPlacePlanFactory
{
    /** @var Parcel */
    private $fallbackParcel;

    public function __construct(Parcel $fallbackParcel)
    {
        $this->fallbackParcel = $fallbackParcel;
    }

    public function create(MappedPackage $package, string $barcodePrefix, bool $combineItems = false): PlacePlan
    {
        if ('' === trim($barcodePrefix)) {
            throw new InvalidArgumentException('A place barcode prefix is required.');
        }

        if ($combineItems) {
            return $this->combinedPlan($package, $barcodePrefix);
        }

        $places = [];
        foreach ($package->getItems() as $itemIndex => $item) {
            if (! $item->isShippable()) {
                continue;
            }

            $originalParcel = $item->getParcel();
            $places[]       = new EffectivePlace(
                $barcodePrefix . '-place-' . ($itemIndex + 1),
                $originalParcel,
                $originalParcel ?? $this->fallbackParcel,
                [ new PlaceAllocation($itemIndex, $item->getQuantity()) ],
            );
        }

        return new PlacePlan($package, $places);
    }

    private function combinedPlan(MappedPackage $package, string $barcodePrefix): PlacePlan
    {
        $allocations = [];
        $length = 0;
        $width = 0;
        $height = 0;
        $weight = 0;
        $complete = true;
        foreach ($package->getItems() as $itemIndex => $item) {
            if (! $item->isShippable()) {
                continue;
            }
            $original = $item->getParcel();
            $parcel = $original ?? $this->fallbackParcel;
            $complete = $complete && null !== $original;
            $sides = [
                $parcel->getLengthMillimeters(),
                $parcel->getWidthMillimeters(),
                $parcel->getHeightMillimeters(),
            ];
            rsort($sides, SORT_NUMERIC);
            $length = max($length, $sides[0]);
            $width = max($width, $sides[1]);
            if ($sides[2] > intdiv(PHP_INT_MAX - $height, $item->getQuantity())) {
                throw new InvalidArgumentException('Combined place dimensions exceed the supported range.');
            }
            $height += $sides[2] * $item->getQuantity();

            // Mapped parcels already contain the line weight, but a fallback is per unit.
            $weightQuantity = null === $original ? $item->getQuantity() : 1;
            if ($parcel->getWeightGrams() > intdiv(PHP_INT_MAX - $weight, $weightQuantity)) {
                throw new InvalidArgumentException('Combined place weight exceeds the supported range.');
            }
            $weight += $parcel->getWeightGrams() * $weightQuantity;
            $allocations[] = new PlaceAllocation($itemIndex, $item->getQuantity());
        }

        if ([] === $allocations) {
            throw new InvalidArgumentException('A place plan requires at least one shippable item.');
        }
        $parcel = new Parcel($length, $width, $height, $weight);

        return new PlacePlan($package, [
            new EffectivePlace($barcodePrefix . '-place-1', $complete ? $parcel : null, $parcel, $allocations),
        ]);
    }
}
