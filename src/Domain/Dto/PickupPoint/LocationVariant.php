<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Dto\PickupPoint;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Security\Input\PlainTextIdentifier;

/** A provider-supplied settlement candidate, never an automatically selected city. */
final class LocationVariant
{
    /** @var int */ private $geoId;
    /** @var string */ private $address;

    public function __construct(int $geoId, string $address)
    {
        if (0 >= $geoId || '' === trim($address) || ! PlainTextIdentifier::isValid($address, 1000)) {
            throw new InvalidArgumentException('Location variant is invalid.');
        }
        $this->geoId = $geoId;
        $this->address = $address;
    }

    public function getGeoId(): int
    {
        return $this->geoId;
    }

    public function getAddress(): string
    {
        return $this->address;
    }
}
