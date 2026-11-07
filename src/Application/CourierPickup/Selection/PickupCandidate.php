<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\CourierPickup\Selection;

/** Browser-safe projection. Only token is accepted back as selection authority. */
final class PickupCandidate
{
    /** @var string */ private $token;
    /** @var int */ private $orderId;
    /** @var int */ private $shippingItemId;
    /** @var string */ private $stationId;
    /** @var int */ private $weightGrams;
    /** @var int */ private $volumeMm3;

    public function __construct(string $token, PickupCompositionMember $member)
    {
        $this->token = $token;
        $this->orderId = $member->orderId();
        $this->shippingItemId = $member->shippingItemId();
        $this->stationId = $member->stationId();
        $this->weightGrams = $member->weightGrams();
        $this->volumeMm3 = $member->volumeMm3();
    }

    public function token(): string
    {
        return $this->token;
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
    public function weightGrams(): int
    {
        return $this->weightGrams;
    }
    public function volumeMm3(): int
    {
        return $this->volumeMm3;
    }
}
