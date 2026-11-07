<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\PlacePlan;

use InvalidArgumentException;
use JsonException;
use UnexpectedValueException;
use Yandex\Delivery\WooCommerce\Application\PlacePlan\Manual\ManualPlacePlanFactory;
use Yandex\Delivery\WooCommerce\Checkout\Package\Mapping\MappedPackage;
use Yandex\Delivery\WooCommerce\Domain\Model\PlacePlan;

/**
 * The sole persistence codec for a manual place plan.
 */
final class PlacePlanRecordCodec
{
    /**
     * @throws JsonException
     */
    public function encode(PlacePlan $placePlan): string
    {
        $places = [];
        foreach ($placePlan->getPlaces() as $place) {
            $parcel      = $place->getEffectiveParcel();
            $allocations = [];
            foreach ($place->getAllocations() as $allocation) {
                $allocations[] = [
                    'item_index' => $allocation->getItemIndex(),
                    'quantity'   => $allocation->getQuantity(),
                ];
            }

            $places[] = [
                'barcode'     => $place->getBarcode(),
                'parcel'      => [
                    'length_mm' => $parcel->getLengthMillimeters(),
                    'width_mm'  => $parcel->getWidthMillimeters(),
                    'height_mm' => $parcel->getHeightMillimeters(),
                    'weight_g'  => $parcel->getWeightGrams(),
                ],
                'allocations' => $allocations,
            ];
        }

        return json_encode([ 'places' => $places ], JSON_THROW_ON_ERROR);
    }

    public function decode(string $record, MappedPackage $package): PlacePlan
    {
        try {
            $decoded = json_decode($record, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve the previous Throwable; this does not render output.
            throw new UnexpectedValueException('Persisted place plan is invalid JSON.', 0, $exception);
        }

        if (! is_array($decoded) || ! isset($decoded['places']) || ! is_array($decoded['places'])) {
            throw new UnexpectedValueException('Persisted place plan is incomplete.');
        }

        try {
            return (new ManualPlacePlanFactory())->create($package, $decoded['places']);
        } catch (InvalidArgumentException $exception) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve the previous Throwable; this does not render output.
            throw new UnexpectedValueException('Persisted place plan no longer matches the package.', 0, $exception);
        }
    }
}
