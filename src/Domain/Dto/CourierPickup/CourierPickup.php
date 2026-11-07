<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Dto\CourierPickup;

use InvalidArgumentException;

/** A pickup returned by the scheduled-list or retrieve provider operations. */
final class CourierPickup
{
    public const STATUS_SCHEDULED = 'scheduled';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_CANCELLED = 'cancelled';

    /** @var string */
    private $pickupId;
    /** @var string */
    private $status;

    public function __construct(string $pickupId, string $status)
    {
        if ('' === trim($pickupId)) {
            throw new InvalidArgumentException('Pickup ID is required.');
        }
        if ('' === trim($status)) {
            throw new InvalidArgumentException('Pickup status is invalid.');
        }

        $this->pickupId = $pickupId;
        $this->status   = $status;
    }

    public function getPickupId(): string
    {
        return $this->pickupId;
    }

    public function getStatus(): string
    {
        return $this->status;
    }
}
