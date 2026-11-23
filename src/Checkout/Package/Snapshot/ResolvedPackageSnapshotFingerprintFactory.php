<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Checkout\Package\Snapshot;

use JsonException;
use Yandex\Delivery\WooCommerce\Checkout\Package\Mapping\MappedPackage;
use Yandex\Delivery\WooCommerce\Checkout\Package\Place\EffectivePlace;
use Yandex\Delivery\WooCommerce\Domain\Model\PlacePlan;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\MoneyRUB;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\PackageScope;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\Parcel;

/**
 * Produces a canonical digest of every resolved value relevant to order drift.
 */
final class ResolvedPackageSnapshotFingerprintFactory
{
    /**
     * @param array<string, mixed> $provenance
     */
    public function create(
        PackageScope $scope,
        MappedPackage $package,
        PlacePlan $placePlan,
        MoneyRUB $declaredValue,
        array $provenance
    ): string {
        return hash('sha256', $this->encode($this->payload($scope, $package, $placePlan, $declaredValue, $provenance)));
    }

    /**
     * @param array<string, mixed> $provenance
     * @return array<string, mixed>
     */
    private function payload(
        PackageScope $scope,
        MappedPackage $package,
        PlacePlan $placePlan,
        MoneyRUB $declaredValue,
        array $provenance
    ): array {
        $lines = [];
        foreach ($package->getItems() as $line) {
            $lines[] = [
                'sku'                    => $line->getSku(),
                'name'                   => $line->getName(),
                'product_type'           => $line->getProductType(),
                'quantity'               => $line->getQuantity(),
                'discounted_total_minor' => $line->getDiscountedTotal()->getMinorUnits(),
                'tax_total_minor'        => $line->getTaxTotal()->getMinorUnits(),
                'shippable'              => $line->isShippable(),
                'product_physical_fallback_applied' => $line->isPhysicalFallbackApplied(),
                'parcel'                 => null === $line->getParcel() ? null : $line->getParcel()->lineMeasurements(),
            ];
        }

        $places = [];
        foreach ($placePlan->getPlaces() as $place) {
            $places[] = $this->place($place);
        }

        return [
            'scope'                => [
                'package_key'                 => $scope->getPackageKey(),
                'shipping_method_instance_id' => $scope->getShippingMethodInstanceId(),
            ],
            'lines'                => $lines,
            'item_services'        => [
                'fitting' => $package->isFittingRequired(),
                'particular_items_refuse' => $package->isPartialRefusalRequired(),
            ],
            'places'               => $places,
            'declared_value_minor' => $declaredValue->getMinorUnits(),
            'provenance'           => $this->canonicalizeProvenance($provenance),
        ];
    }

    /** @return array<string, mixed> */
    private function place(EffectivePlace $place): array
    {
        $allocations = [];
        foreach ($place->getAllocations() as $allocation) {
            $allocations[] = [
                'item_index' => $allocation->getItemIndex(),
                'quantity'   => $allocation->getQuantity(),
            ];
        }

        return [
            'barcode'          => $place->getBarcode(),
            'original_parcel'  => $this->parcel($place->getOriginalParcel()),
            'effective_parcel' => $this->parcel($place->getEffectiveParcel()),
            'allocations'      => $allocations,
        ];
    }

    /** @return array<string, int>|null */
    private function parcel(?Parcel $parcel): ?array
    {
        if (null === $parcel) {
            return null;
        }

        return [
            'length_mm'    => $parcel->getLengthMillimeters(),
            'width_mm'     => $parcel->getWidthMillimeters(),
            'height_mm'    => $parcel->getHeightMillimeters(),
            'weight_grams' => $parcel->getWeightGrams(),
        ];
    }

    /**
     * @param array<string, mixed> $provenance
     * @return array<string, mixed>
     */
    public function canonicalizeProvenance(array $provenance): array
    {
        return $this->canonicalize($provenance);
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private function canonicalize($value)
    {
        if (! is_array($value)) {
            return $value;
        }

        $canonical = [];
        foreach ($value as $key => $child) {
            $canonical[ $key ] = $this->canonicalize($child);
        }

        if (array_keys($value) !== range(0, count($value) - 1)) {
            ksort($canonical, SORT_STRING);
        }

        return $canonical;
    }

    /** @param array<string, mixed> $value */
    private function encode(array $value): string
    {
        try {
            return json_encode(
                $value,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
            );
        } catch (JsonException $exception) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve the previous Throwable; this does not render output.
            throw new \InvalidArgumentException('Resolved package fingerprint data cannot be encoded.', 0, $exception);
        }
    }
}
