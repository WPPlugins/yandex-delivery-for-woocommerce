<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Model\PickupPoint;

use InvalidArgumentException;

/** A weekly schedule rule; null times preserve an incomplete provider rule. */
final class PickupPointScheduleRestriction
{
    /** @var int[] */
    private $days;

    /** @var int|null */
    private $timeFromMinutes;

    /** @var int|null */
    private $timeToMinutes;

    /** @param int[] $days */
    public function __construct(array $days, ?int $timeFromMinutes, ?int $timeToMinutes)
    {
        $seen = [];
        foreach ($days as $day) {
            if (! is_int($day) || 1 > $day || 7 < $day || isset($seen[ $day ])) {
                throw new InvalidArgumentException('Pickup point schedule days are invalid.');
            }
            $seen[ $day ] = true;
        }
        foreach ([ $timeFromMinutes, $timeToMinutes ] as $minutes) {
            if (null !== $minutes && (0 > $minutes || 1439 < $minutes)) {
                throw new InvalidArgumentException('Pickup point schedule time is invalid.');
            }
        }

        $this->days            = array_values($days);
        $this->timeFromMinutes = $timeFromMinutes;
        $this->timeToMinutes   = $timeToMinutes;
    }

    /** @return int[] */
    public function getDays(): array
    {
        return $this->days;
    }

    public function getTimeFromMinutes(): ?int
    {
        return $this->timeFromMinutes;
    }

    public function getTimeToMinutes(): ?int
    {
        return $this->timeToMinutes;
    }
}
