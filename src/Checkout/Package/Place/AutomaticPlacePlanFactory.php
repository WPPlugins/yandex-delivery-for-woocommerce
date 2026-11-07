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

    public function create(MappedPackage $package, string $barcodePrefix): PlacePlan
    {
        if ('' === trim($barcodePrefix)) {
            throw new InvalidArgumentException('A place barcode prefix is required.');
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
}
