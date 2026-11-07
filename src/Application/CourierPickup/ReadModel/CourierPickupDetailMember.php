<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\CourierPickup\ReadModel;

use DateTimeImmutable;
use InvalidArgumentException;

/** Immutable, presentation-safe projection of one frozen pickup member. */
final class CourierPickupDetailMember
{
    /** @var int */ private $membershipId;
    /** @var int */ private $shipmentId;
    /** @var int */ private $orderId;
    /** @var int */ private $shippingItemId;
    /** @var string */ private $stationId;
    /** @var int */ private $totalWeightGrams;
    /** @var int */ private $totalVolumeCubicMillimeters;
    /** @var string */ private $snapshotSha256;
    /** @var DateTimeImmutable */ private $createdAt;

    public function __construct(
        int $membershipId,
        int $shipmentId,
        int $orderId,
        int $shippingItemId,
        string $stationId,
        int $totalWeightGrams,
        int $totalVolumeCubicMillimeters,
        string $snapshotSha256,
        DateTimeImmutable $createdAt
    ) {
        if (
            1 > $membershipId
            || 1 > $shipmentId
            || 1 > $orderId
            || 1 > $shippingItemId
            || '' === trim($stationId)
            || 191 < strlen($stationId)
            || 1 > $totalWeightGrams
            || 1 > $totalVolumeCubicMillimeters
            || 1 !== preg_match('/^[a-f0-9]{64}$/', $snapshotSha256)
        ) {
            throw new InvalidArgumentException('Courier pickup detail member is invalid.');
        }
        $this->membershipId = $membershipId;
        $this->shipmentId = $shipmentId;
        $this->orderId = $orderId;
        $this->shippingItemId = $shippingItemId;
        $this->stationId = $stationId;
        $this->totalWeightGrams = $totalWeightGrams;
        $this->totalVolumeCubicMillimeters = $totalVolumeCubicMillimeters;
        $this->snapshotSha256 = $snapshotSha256;
        $this->createdAt = $createdAt;
    }

    public function membershipId(): int
    {
        return $this->membershipId;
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
    public function snapshotSha256(): string
    {
        return $this->snapshotSha256;
    }
    public function createdAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }
}
