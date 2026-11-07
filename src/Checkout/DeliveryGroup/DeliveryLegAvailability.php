<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Checkout\DeliveryGroup;

/** Instance-level modes which may be attempted for one delivery leg. */
final class DeliveryLegAvailability
{
    /** @var bool */
    private $courierAvailable;

    /** @var bool */
    private $pickupAvailable;

    public function __construct(bool $courierAvailable, bool $pickupAvailable)
    {
        $this->courierAvailable = $courierAvailable;
        $this->pickupAvailable  = $pickupAvailable;
    }

    public function isAvailable(string $mode): bool
    {
        DeliveryMode::assertValid($mode);

        return DeliveryMode::COURIER === $mode
            ? $this->courierAvailable
            : $this->pickupAvailable;
    }

    public function isCourierAvailable(): bool
    {
        return $this->courierAvailable;
    }

    public function isPickupAvailable(): bool
    {
        return $this->pickupAvailable;
    }
}
