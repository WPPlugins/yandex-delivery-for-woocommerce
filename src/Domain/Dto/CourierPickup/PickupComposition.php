<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Dto\CourierPickup;

use InvalidArgumentException;
use OverflowException;
use RuntimeException;

/** Canonical, deterministic 1..50-shipment pickup composition. */
final class PickupComposition
{
    public const MAX_SHIPMENTS = 50;

    /** @var PickupShipmentSnapshot[] */ private $shipments;
    /** @var string */ private $stationId;
    /** @var int */ private $totalWeightGrams;
    /** @var int */ private $totalVolumeCubicMillimeters;
    /** @var string */ private $json;

    /** @param PickupShipmentSnapshot[] $shipments */
    public function __construct(array $shipments)
    {
        if ([] === $shipments || self::MAX_SHIPMENTS < count($shipments)) {
            throw new InvalidArgumentException('Pickup composition must contain between 1 and 50 shipments.');
        }
        foreach ($shipments as $shipment) {
            if (! $shipment instanceof PickupShipmentSnapshot) {
                throw new InvalidArgumentException('Pickup composition contains an invalid shipment.');
            }
        }
        usort(
            $shipments,
            static function (PickupShipmentSnapshot $left, PickupShipmentSnapshot $right): int {
                return $left->shipmentId() <=> $right->shipmentId();
            },
        );

        $station = $shipments[0]->stationId();
        $seen = [];
        $weight = 0;
        $volume = 0;
        foreach ($shipments as $shipment) {
            if (! hash_equals($station, $shipment->stationId())) {
                throw new InvalidArgumentException('Pickup composition shipments must use one warehouse.');
            }
            if (isset($seen[ $shipment->shipmentId() ])) {
                throw new InvalidArgumentException('Pickup composition shipment identities must be unique.');
            }
            $seen[ $shipment->shipmentId() ] = true;
            $weight = self::add($weight, $shipment->totalWeightGrams());
            $volume = self::add($volume, $shipment->totalVolumeCubicMillimeters());
        }

        $this->shipments = array_values($shipments);
        $this->stationId = $station;
        $this->totalWeightGrams = $weight;
        $this->totalVolumeCubicMillimeters = $volume;
        $this->json = self::encode($this->toCanonicalArray());
    }

    /** @return PickupShipmentSnapshot[] */
    public function shipments(): array
    {
        return $this->shipments;
    }

    public function stationId(): string
    {
        return $this->stationId;
    }

    public function shipmentCount(): int
    {
        return count($this->shipments);
    }

    public function totalWeightGrams(): int
    {
        return $this->totalWeightGrams;
    }

    public function totalVolumeCubicMillimeters(): int
    {
        return $this->totalVolumeCubicMillimeters;
    }

    /** Exact decimal conversion without floating-point arithmetic. */
    public function volumeCubicMeters(): string
    {
        $whole = intdiv($this->totalVolumeCubicMillimeters, 1000000000);
        $fraction = $this->totalVolumeCubicMillimeters % 1000000000;
        if (0 === $fraction) {
            return (string) $whole;
        }

        return $whole . '.' . rtrim(str_pad((string) $fraction, 9, '0', STR_PAD_LEFT), '0');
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
            'version'          => 1,
            'station_id'       => $this->stationId,
            'shipment_count'   => count($this->shipments),
            'total_weight_g'   => $this->totalWeightGrams,
            'total_volume_mm3' => $this->totalVolumeCubicMillimeters,
            'shipments'        => array_map(
                static function (PickupShipmentSnapshot $shipment): array {
                    return $shipment->toCanonicalArray();
                },
                $this->shipments,
            ),
        ];
    }

    private static function add(int $left, int $right): int
    {
        if ($left > PHP_INT_MAX - $right) {
            throw new OverflowException('Pickup composition totals exceed the supported integer range.');
        }

        return $left + $right;
    }

    /** @param array<string,mixed> $value */
    private static function encode(array $value): string
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Domain code cannot depend on WordPress functions.
        $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (! is_string($json)) {
            throw new RuntimeException('Pickup composition cannot be encoded.');
        }

        return $json;
    }
}
