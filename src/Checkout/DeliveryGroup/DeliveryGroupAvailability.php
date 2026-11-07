<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Checkout\DeliveryGroup;

use InvalidArgumentException;

/** Intersection of the modes available across every leg in a group. */
final class DeliveryGroupAvailability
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

    /** @param DeliveryLeg[] $legs */
    public static function fromLegs(array $legs): self
    {
        if ([] === $legs) {
            throw new InvalidArgumentException('Delivery group availability requires at least one leg.');
        }

        $courier = true;
        $pickup  = true;
        foreach ($legs as $leg) {
            if (! $leg instanceof DeliveryLeg) {
                throw new InvalidArgumentException('Delivery group availability accepts delivery legs only.');
            }

            $courier = $courier && $leg->getAvailability()->isCourierAvailable();
            $pickup  = $pickup && $leg->getAvailability()->isPickupAvailable();
        }

        return new self($courier, $pickup);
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

    /** @return string[] */
    public function availableModes(): array
    {
        $modes = [];
        foreach (DeliveryMode::all() as $mode) {
            if ($this->isAvailable($mode)) {
                $modes[] = $mode;
            }
        }

        return $modes;
    }
}
