<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Dto\CourierPickup;

use InvalidArgumentException;
use OverflowException;
use RuntimeException;

/** Immutable local evidence for one shipment included in a pickup. */
final class PickupShipmentSnapshot
{
    /** @var int */ private $shipmentId;
    /** @var int */ private $orderId;
    /** @var int */ private $shippingItemId;
    /** @var string */ private $providerRequestId;
    /** @var string */ private $stationId;
    /** @var PickupParcelSnapshot[] */ private $parcels;
    /** @var int */ private $totalWeightGrams;
    /** @var int */ private $totalVolumeCubicMillimeters;
    /** @var string */ private $json;

    /** @param PickupParcelSnapshot[] $parcels */
    public function __construct(
        int $shipmentId,
        int $orderId,
        int $shippingItemId,
        string $providerRequestId,
        string $stationId,
        array $parcels
    ) {
        if (
            1 > $shipmentId
            || 1 > $orderId
            || 1 > $shippingItemId
            || '' === trim($providerRequestId)
            || '' === trim($stationId)
            || 191 < strlen($stationId)
            || [] === $parcels
        ) {
            throw new InvalidArgumentException('Pickup shipment snapshot is incomplete.');
        }

        $weight = 0;
        $volume = 0;
        foreach ($parcels as $parcel) {
            if (! $parcel instanceof PickupParcelSnapshot) {
                throw new InvalidArgumentException('Pickup shipment parcels are invalid.');
            }
        }
        usort(
            $parcels,
            static function (PickupParcelSnapshot $left, PickupParcelSnapshot $right): int {
                return $left->canonicalSortKey() <=> $right->canonicalSortKey();
            },
        );

        foreach ($parcels as $parcel) {
            $weight = self::add($weight, $parcel->weightGrams());
            $volume = self::add($volume, $parcel->volumeCubicMillimeters());
        }

        $this->shipmentId = $shipmentId;
        $this->orderId = $orderId;
        $this->shippingItemId = $shippingItemId;
        $this->providerRequestId = $providerRequestId;
        $this->stationId = $stationId;
        $this->parcels = array_values($parcels);
        $this->totalWeightGrams = $weight;
        $this->totalVolumeCubicMillimeters = $volume;
        $this->json = self::encode($this->toCanonicalArray());
    }

    public function shipmentId(): int
    {
        return $this->shipmentId;
    }

    public function orderId(): int
    {
        return $this->orderId;
    }

    public function shippingItemId(): int
    {
        return $this->shippingItemId;
    }

    public function stationId(): string
    {
        return $this->stationId;
    }

    public function totalWeightGrams(): int
    {
        return $this->totalWeightGrams;
    }

    public function totalVolumeCubicMillimeters(): int
    {
        return $this->totalVolumeCubicMillimeters;
    }

    public function json(): string
    {
        return $this->json;
    }

    public function sha256(): string
    {
        return hash('sha256', $this->json);
    }

    /** @return array<string,mixed> */
    public function toCanonicalArray(): array
    {
        return [
            'shipment_id'        => $this->shipmentId,
            'order_id'           => $this->orderId,
            'shipping_item_id'   => $this->shippingItemId,
            'provider_request_id' => $this->providerRequestId,
            'station_id'         => $this->stationId,
            'parcels'            => array_map(
                static function (PickupParcelSnapshot $parcel): array {
                    return $parcel->toCanonicalArray();
                },
                $this->parcels,
            ),
            'total_weight_g'     => $this->totalWeightGrams,
            'total_volume_mm3'   => $this->totalVolumeCubicMillimeters,
        ];
    }

    private static function add(int $left, int $right): int
    {
        if ($left > PHP_INT_MAX - $right) {
            throw new OverflowException('Pickup shipment totals exceed the supported integer range.');
        }

        return $left + $right;
    }

    /** @param array<string,mixed> $value */
    private static function encode(array $value): string
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Domain code cannot depend on WordPress functions.
        $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (! is_string($json)) {
            throw new RuntimeException('Pickup shipment snapshot cannot be encoded.');
        }

        return $json;
    }
}
