<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\PlacePlan\Manual;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Checkout\Package\Mapping\MappedPackage;
use Yandex\Delivery\WooCommerce\Checkout\Package\Place\EffectivePlace;
use Yandex\Delivery\WooCommerce\Domain\Model\PlaceAllocation;
use Yandex\Delivery\WooCommerce\Domain\Model\PlacePlan;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\Parcel;
use Yandex\Delivery\WooCommerce\Security\Input\PlainTextIdentifier;

/**
 * Builds the existing place-plan aggregate from normalized admin input.
 *
 * @phpstan-type ManualAllocation array{item_index: int|string, quantity: int|string}
 * @phpstan-type ManualParcel array{
 *     length_mm: int|string,
 *     width_mm: int|string,
 *     height_mm: int|string,
 *     weight_g: int|string
 * }
 * @phpstan-type ManualPlace array{barcode: string, parcel: ManualParcel, allocations: array<int, ManualAllocation>}
 */
final class ManualPlacePlanFactory
{
    /**
     * @param ManualPlace[] $places
     */
    public function create(MappedPackage $package, array $places): PlacePlan
    {
        if ([] === $places) {
            throw new InvalidArgumentException('A manual place plan requires at least one place.');
        }

        $effectivePlaces = [];
        $barcodes        = [];

        foreach ($places as $place) {
            if (! is_array($place)) {
                throw new InvalidArgumentException('Manual places must be structured input.');
            }

            $barcode = $this->barcode($place);
            if (isset($barcodes[ $barcode ])) {
                throw new InvalidArgumentException('Manual place barcodes must be unique.');
            }
            $barcodes[ $barcode ] = true;

            $parcel      = $this->parcel($place);
            $allocations = $this->allocations($place);

            $effectivePlaces[] = new EffectivePlace($barcode, $parcel, $parcel, $allocations);
        }

        return new PlacePlan($package, $effectivePlaces);
    }

    /**
     * @param array<string, mixed> $place
     */
    private function barcode(array $place): string
    {
        if (
            ! array_key_exists('barcode', $place)
            || ! is_string($place['barcode'])
            || ! PlainTextIdentifier::isValid($place['barcode'])
        ) {
            throw new InvalidArgumentException('A manual place barcode is required.');
        }

        return $place['barcode'];
    }

    /**
     * @param array<string, mixed> $place
     */
    private function parcel(array $place): Parcel
    {
        if (! isset($place['parcel']) || ! is_array($place['parcel'])) {
            throw new InvalidArgumentException('A manual place requires a parcel.');
        }

        $parcel = $place['parcel'];

        return new Parcel(
            $this->positiveInteger($parcel, 'length_mm', 'Manual parcel length must be a positive integer.'),
            $this->positiveInteger($parcel, 'width_mm', 'Manual parcel width must be a positive integer.'),
            $this->positiveInteger($parcel, 'height_mm', 'Manual parcel height must be a positive integer.'),
            $this->positiveInteger($parcel, 'weight_g', 'Manual parcel weight must be a positive integer.'),
        );
    }

    /**
     * @param array<string, mixed> $place
     * @return PlaceAllocation[]
     */
    private function allocations(array $place): array
    {
        if (! isset($place['allocations']) || ! is_array($place['allocations']) || [] === $place['allocations']) {
            throw new InvalidArgumentException('A manual place requires allocations.');
        }

        $allocations = [];
        foreach ($place['allocations'] as $allocation) {
            if (! is_array($allocation)) {
                throw new InvalidArgumentException('Manual place allocations must be structured input.');
            }

            $allocations[] = new PlaceAllocation(
                $this->nonNegativeInteger(
                    $allocation,
                    'item_index',
                    'Manual allocation item index must be a non-negative integer.',
                ),
                $this->positiveInteger(
                    $allocation,
                    'quantity',
                    'Manual allocation quantity must be a positive integer.',
                ),
            );
        }

        return $allocations;
    }

    /**
     * @param array<string, mixed> $input
     */
    private function positiveInteger(array $input, string $field, string $message): int
    {
        $value = $this->integer($input, $field, $message);
        if (0 >= $value) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception data is internal; presentation adapters escape output.
            throw new InvalidArgumentException($message);
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $input
     */
    private function nonNegativeInteger(array $input, string $field, string $message): int
    {
        $value = $this->integer($input, $field, $message);
        if (0 > $value) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception data is internal; presentation adapters escape output.
            throw new InvalidArgumentException($message);
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $input
     */
    private function integer(array $input, string $field, string $message): int
    {
        if (! array_key_exists($field, $input)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception data is internal; presentation adapters escape output.
            throw new InvalidArgumentException($message);
        }

        $value = $input[ $field ];
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^-?\d+$/', $value)) {
            $negative = '-' === $value[0];
            $digits   = ltrim($negative ? substr($value, 1) : $value, '0');
            $digits   = '' === $digits ? '0' : $digits;
            $limit    = $negative ? ltrim((string) PHP_INT_MIN, '-') : (string) PHP_INT_MAX;

            if (
                strlen($digits) > strlen($limit) || (strlen($digits) === strlen($limit) && 0 < strcmp($digits, $limit))
            ) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception data is internal; presentation adapters escape output.
                throw new InvalidArgumentException($message);
            }

            return (int) $value;
        }

        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception data is internal; presentation adapters escape output.
        throw new InvalidArgumentException($message);
    }
}
