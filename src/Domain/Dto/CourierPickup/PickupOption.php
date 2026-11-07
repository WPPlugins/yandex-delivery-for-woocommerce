<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Dto\CourierPickup;

use InvalidArgumentException;

/** A provider supplied station-local pickup date and interval. */
final class PickupOption
{
    /** @var string */
    private $date;
    /** @var string */
    private $interval;

    public function __construct(string $date, string $interval)
    {
        if ('' === trim($date) || '' === trim($interval)) {
            throw new InvalidArgumentException('Pickup option date and interval are required.');
        }

        $this->date     = $date;
        $this->interval = $interval;
    }

    public function getDate(): string
    {
        return $this->date;
    }

    public function getInterval(): string
    {
        return $this->interval;
    }
}
