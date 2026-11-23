<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Checkout\Package\Snapshot;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\MetricAmount;
use Yandex\Delivery\WooCommerce\Checkout\Package\Mapping\MappedItem;
use Yandex\Delivery\WooCommerce\Checkout\Package\Mapping\MappedPackage;
use Yandex\Delivery\WooCommerce\Checkout\Package\Place\EffectivePlace;
use Yandex\Delivery\WooCommerce\Domain\Dto\ResolvedPackageSnapshot;
use Yandex\Delivery\WooCommerce\Domain\Model\PlaceAllocation;
use Yandex\Delivery\WooCommerce\Domain\Model\PlacePlan;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\MoneyRUB;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\PackageScope;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\Parcel;

/**
 * Converts a resolved snapshot to a versioned primitive payload and back.
 */
final class ResolvedPackageSnapshotCodec
{
    public const VERSION = 2;

    /** @var ResolvedPackageSnapshotFingerprintFactory */
    private $fingerprints;

    public function __construct(?ResolvedPackageSnapshotFingerprintFactory $fingerprints = null)
    {
        $this->fingerprints = $fingerprints ?? new ResolvedPackageSnapshotFingerprintFactory();
    }

    /** @return array<string, mixed> */
    public function encode(ResolvedPackageSnapshot $snapshot): array
    {
        $scope = $snapshot->getScope();
        $lines = [];
        foreach ($snapshot->getLines() as $line) {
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
        foreach ($snapshot->getPlaces() as $place) {
            $allocations = [];
            foreach ($place->getAllocations() as $allocation) {
                $allocations[] = [
                    'item_index' => $allocation->getItemIndex(),
                    'quantity'   => $allocation->getQuantity(),
                ];
            }

            $places[] = [
                'barcode'          => $place->getBarcode(),
                'original_parcel'  => $this->encodeParcel($place->getOriginalParcel()),
                'effective_parcel' => $this->encodeParcel($place->getEffectiveParcel()),
                'allocations'      => $allocations,
            ];
        }

        return [
            'version'                     => self::VERSION,
            'package_key'                 => $scope->getPackageKey(),
            'shipping_method_instance_id' => $scope->getShippingMethodInstanceId(),
            'lines'                       => $lines,
            'item_services'               => [
                'fitting' => $snapshot->getPackage()->isFittingRequired(),
                'particular_items_refuse' => $snapshot->getPackage()->isPartialRefusalRequired(),
            ],
            'places'                      => $places,
            'declared_value_minor'        => $snapshot->getDeclaredValue()->getMinorUnits(),
            'fingerprint'                 => $snapshot->getFingerprint(),
            'provenance'                  => $this->fingerprints->canonicalizeProvenance($snapshot->getProvenance()),
        ];
    }

    /** @param array<string, mixed> $payload */
    public function decode(array $payload): ResolvedPackageSnapshot
    {
        $this->assertPayload($payload);

        $package = $this->decodePackage($payload['lines'], $payload['item_services']);
        $plan    = $this->decodePlan($package, $payload['places']);
        $scope   = new PackageScope(
            (string) $payload['package_key'],
            (string) $payload['shipping_method_instance_id'],
        );
        $value   = MoneyRUB::fromMinorUnits($payload['declared_value_minor']);

        if (! $package->getDeclaredValue()->equals($value)) {
            throw new InvalidArgumentException('Resolved package payload has an inconsistent declared value.');
        }

        $fingerprint = $this->fingerprints->create($scope, $package, $plan, $value, $payload['provenance']);
        if (! hash_equals((string) $payload['fingerprint'], $fingerprint)) {
            throw new InvalidArgumentException('Resolved package payload fingerprint does not match its contents.');
        }

        return new ResolvedPackageSnapshot(
            $scope,
            $package,
            $plan,
            $value,
            $fingerprint,
            $payload['provenance'],
        );
    }

    /** @return array<string, int>|null */
    private function encodeParcel(?Parcel $parcel): ?array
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
     * @param mixed $lines
     * @param mixed $itemServices
     */
    private function decodePackage($lines, $itemServices): MappedPackage
    {
        if (! is_array($lines)) {
            throw new InvalidArgumentException('Resolved package lines are malformed.');
        }
        if (
            ! is_array($itemServices)
            || ! $this->hasKeys($itemServices, [ 'fitting', 'particular_items_refuse' ])
            || ! is_bool($itemServices['fitting'])
            || ! is_bool($itemServices['particular_items_refuse'])
        ) {
            throw new InvalidArgumentException('Resolved package item services are malformed.');
        }

        $items = [];
        foreach ($lines as $line) {
            if (
                ! is_array($line) || ! $this->hasKeys(
                    $line,
                    [
                        'sku',
                        'name',
                        'product_type',
                        'quantity',
                        'discounted_total_minor',
                        'tax_total_minor',
                        'shippable',
                        'product_physical_fallback_applied',
                        'parcel',
                    ],
                )
                || ! is_string($line['sku']) || ! is_string($line['name']) || ! is_string($line['product_type'])
                || ! is_int($line['quantity'])
                    || ! is_int($line['discounted_total_minor'])
                    || ! is_int($line['tax_total_minor'])
                || ! is_bool($line['shippable']) || ! is_bool($line['product_physical_fallback_applied'])
            ) {
                throw new InvalidArgumentException('Resolved package line is malformed.');
            }

            $items[] = new MappedItem(
                $line['sku'],
                $line['name'],
                $line['product_type'],
                $line['quantity'],
                MoneyRUB::fromMinorUnits($line['discounted_total_minor']),
                MoneyRUB::fromMinorUnits($line['tax_total_minor']),
                $line['shippable'],
                $this->decodeLineParcel($line['parcel']),
                $line['product_physical_fallback_applied'],
            );
        }

        return new MappedPackage(
            $items,
            $itemServices['fitting'],
            $itemServices['particular_items_refuse'],
        );
    }

    /** @param mixed $places */
    private function decodePlan(MappedPackage $package, $places): PlacePlan
    {
        if (! is_array($places)) {
            throw new InvalidArgumentException('Resolved package places are malformed.');
        }

        $resolved = [];
        foreach ($places as $place) {
            if (
                ! is_array($place) || ! $this->hasKeys(
                    $place,
                    [ 'barcode', 'original_parcel', 'effective_parcel', 'allocations' ],
                )
                || ! is_string($place['barcode']) || ! is_array($place['allocations'])
            ) {
                throw new InvalidArgumentException('Resolved package place is malformed.');
            }

            $allocations = [];
            foreach ($place['allocations'] as $allocation) {
                if (
                    ! is_array($allocation) || ! $this->hasKeys($allocation, [ 'item_index', 'quantity' ])
                    || ! is_int($allocation['item_index']) || ! is_int($allocation['quantity'])
                ) {
                    throw new InvalidArgumentException('Resolved package allocation is malformed.');
                }

                $allocations[] = new PlaceAllocation($allocation['item_index'], $allocation['quantity']);
            }

            $effectiveParcel = $this->decodeParcel($place['effective_parcel']);
            if (null === $effectiveParcel) {
                throw new InvalidArgumentException('Resolved package place requires an effective parcel.');
            }

            $resolved[] = new EffectivePlace(
                $place['barcode'],
                $this->decodeParcel($place['original_parcel']),
                $effectiveParcel,
                $allocations,
            );
        }

        return new PlacePlan($package, $resolved);
    }

    /** @param mixed $payload */
    private function decodeLineParcel($payload): ?Parcel
    {
        $keys = ['length_mm', 'width_mm', 'height_mm', 'weight_grams'];
        if (! is_array($payload) || ! $this->hasKeys($payload, $keys)) {
            return $this->decodeParcel($payload);
        }
        $amounts = [];
        foreach ($keys as $key) {
            $value = $payload[$key];
            if (! is_int($value) && ! is_string($value)) {
                throw new InvalidArgumentException('Resolved package line measurement is malformed.');
            }
            $amounts[] = MetricAmount::parse((string) $value);
        }

        return Parcel::measured(...$amounts);
    }

    /** @param mixed $payload */
    private function decodeParcel($payload): ?Parcel
    {
        if (null === $payload) {
            return null;
        }

        if (
            ! is_array($payload) || ! $this->hasKeys($payload, [ 'length_mm', 'width_mm', 'height_mm', 'weight_grams' ])
            || ! is_int($payload['length_mm']) || ! is_int($payload['width_mm'])
            || ! is_int($payload['height_mm']) || ! is_int($payload['weight_grams'])
        ) {
            throw new InvalidArgumentException('Resolved package parcel is malformed.');
        }

        return new Parcel(
            $payload['length_mm'],
            $payload['width_mm'],
            $payload['height_mm'],
            $payload['weight_grams'],
        );
    }

    /** @param array<string, mixed> $payload */
    private function assertPayload(array $payload): void
    {
        if (
            self::VERSION !== ($payload['version'] ?? null)
            || ! $this->hasKeys(
                $payload,
                [
                    'package_key',
                    'shipping_method_instance_id',
                    'lines',
                    'item_services',
                    'places',
                    'declared_value_minor',
                    'fingerprint',
                    'provenance',
                ],
            )
            || ! is_string($payload['package_key']) || '' === $payload['package_key']
            || ! is_string($payload['shipping_method_instance_id']) || '' === $payload['shipping_method_instance_id']
            || ! is_int($payload['declared_value_minor'])
                || ! is_string($payload['fingerprint'])
                || '' === $payload['fingerprint']
            || ! is_array($payload['provenance'])
        ) {
            throw new InvalidArgumentException('Resolved package payload is malformed.');
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @param list<string> $keys
     */
    private function hasKeys(array $payload, array $keys): bool
    {
        foreach ($keys as $key) {
            if (! array_key_exists($key, $payload)) {
                return false;
            }
        }

        return true;
    }
}
