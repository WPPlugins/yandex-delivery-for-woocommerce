<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\CourierPickup\Selection;

// phpcs:disable Generic.Files.LineLength.TooLong -- Constructor mirrors the immutable canonical member contract.

/** Revalidated server-only member ready for atomic persistence by P65-S03. */
final class PickupCompositionMember
{
    /** @var int */ private $shipmentId;
    /** @var string */ private $shipmentKey;
    /** @var int */ private $orderId;
    /** @var int */ private $shippingItemId;
    /** @var string */ private $operatorRequestId;
    /** @var string */ private $providerRequestId;
    /** @var string */ private $stationId;
    /** @var array<int,array{length_mm:int,width_mm:int,height_mm:int,weight_g:int}> */ private $parcels;
    /** @var int */ private $weightGrams;
    /** @var int */ private $volumeMm3;
    /** @var string */ private $fingerprint;

    /** @param array<int,array{length_mm:int,width_mm:int,height_mm:int,weight_g:int}> $parcels */
    public function __construct(int $shipmentId, string $shipmentKey, int $orderId, int $shippingItemId, string $operatorRequestId, string $providerRequestId, string $stationId, array $parcels, int $weightGrams, int $volumeMm3, string $fingerprint)
    {
        $this->shipmentId = $shipmentId;
        $this->shipmentKey = $shipmentKey;
        $this->orderId = $orderId;
        $this->shippingItemId = $shippingItemId;
        $this->operatorRequestId = $operatorRequestId;
        $this->providerRequestId = $providerRequestId;
        $this->stationId = $stationId;
        $this->parcels = $parcels;
        $this->weightGrams = $weightGrams;
        $this->volumeMm3 = $volumeMm3;
        $this->fingerprint = $fingerprint;
    }

    public function shipmentId(): int
    {
        return $this->shipmentId;
    }
    public function shipmentKey(): string
    {
        return $this->shipmentKey;
    }
    public function orderId(): int
    {
        return $this->orderId;
    }
    public function shippingItemId(): int
    {
        return $this->shippingItemId;
    }
    public function operatorRequestId(): string
    {
        return $this->operatorRequestId;
    }
    public function providerRequestId(): string
    {
        return $this->providerRequestId;
    }
    public function stationId(): string
    {
        return $this->stationId;
    }
    /** @return array<int,array{length_mm:int,width_mm:int,height_mm:int,weight_g:int}> */
    public function parcels(): array
    {
        return $this->parcels;
    }
    public function weightGrams(): int
    {
        return $this->weightGrams;
    }
    public function volumeMm3(): int
    {
        return $this->volumeMm3;
    }
    public function fingerprint(): string
    {
        return $this->fingerprint;
    }

    /** @return array<string,mixed> */
    public function canonicalData(): array
    {
        return [
            'shipment_id' => $this->shipmentId,
            'shipment_key' => $this->shipmentKey,
            'order_id' => $this->orderId,
            'shipping_item_id' => $this->shippingItemId,
            'operator_request_id' => $this->operatorRequestId,
            'provider_request_id' => $this->providerRequestId,
            'station_id' => $this->stationId,
            'parcels' => $this->parcels,
            'weight_g' => $this->weightGrams,
            'volume_mm3' => $this->volumeMm3,
        ];
    }
}
