<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Model\PickupPoint;

use InvalidArgumentException;

/** Provider-local schedule with explicit completeness retained for later projection. */
final class PickupPointSchedule
{
    /** @var int|null */
    private $timeZoneOffsetHours;

    /** @var PickupPointScheduleRestriction[] */
    private $restrictions;

    /** @param PickupPointScheduleRestriction[] $restrictions */
    public function __construct(?int $timeZoneOffsetHours, array $restrictions)
    {
        foreach ($restrictions as $restriction) {
            if (! $restriction instanceof PickupPointScheduleRestriction) {
                throw new InvalidArgumentException('Pickup point schedule restrictions must be typed values.');
            }
        }

        $this->timeZoneOffsetHours = $timeZoneOffsetHours;
        $this->restrictions        = array_values($restrictions);
    }

    public function getTimeZoneOffsetHours(): ?int
    {
        return $this->timeZoneOffsetHours;
    }

    /** @return PickupPointScheduleRestriction[] */
    public function getRestrictions(): array
    {
        return $this->restrictions;
    }
}
