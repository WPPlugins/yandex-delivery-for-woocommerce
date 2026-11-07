<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\CourierPickup\ReadModel;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Domain\Model\CourierPickupState;

/** Safe local pickup reference for compact admin projections. */
final class PickupMembership
{
    /** @var int */ private $pickupId;
    /** @var string */ private $state;

    public function __construct(int $pickupId, string $state)
    {
        if (1 > $pickupId) {
            throw new InvalidArgumentException('Pickup membership ID is invalid.');
        }
        CourierPickupState::fromString($state);
        $this->pickupId = $pickupId;
        $this->state = $state;
    }

    public function pickupId(): int
    {
        return $this->pickupId;
    }

    public function state(): string
    {
        return $this->state;
    }
}
