<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Dto;

/** Independently available recipient tracking details, not the platform request ID. */
final class ShipmentTrackingInfo
{
    private ?string $number;

    private ?string $url;

    public function __construct(?string $number = null, ?string $url = null)
    {
        $this->number = $number;
        $this->url = $url;
    }

    public function getNumber(): ?string
    {
        return $this->number;
    }

    public function getUrl(): ?string
    {
        return $this->url;
    }
}
