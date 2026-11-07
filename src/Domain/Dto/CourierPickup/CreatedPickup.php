<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Dto\CourierPickup;

use InvalidArgumentException;

/** External identity assigned after creating a courier pickup. */
final class CreatedPickup
{
    /** @var string */
    private $pickupId;

    public function __construct(string $pickupId)
    {
        if ('' === trim($pickupId)) {
            throw new InvalidArgumentException('Pickup ID is required.');
        }

        $this->pickupId = $pickupId;
    }

    public function getPickupId(): string
    {
        return $this->pickupId;
    }
}
