<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Dto;

use InvalidArgumentException;

/** Core-owned destination without transport field names. */
final class DeliveryDestination
{
    public const PICKUP  = 'PICKUP';
    public const COURIER = 'COURIER';

    /** @var string */
    private $type;

    /** @var string */
    private $location;

    private function __construct(string $type, string $location)
    {
        if ('' === trim($location)) {
            throw new InvalidArgumentException('Delivery destination is required.');
        }

        $this->type     = $type;
        $this->location = $location;
    }

    public static function pickupStation(string $platformStationId): self
    {
        return new self(self::PICKUP, $platformStationId);
    }

    public static function courierAddress(string $address): self
    {
        return new self(self::COURIER, $address);
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getLocation(): string
    {
        return $this->location;
    }
}
