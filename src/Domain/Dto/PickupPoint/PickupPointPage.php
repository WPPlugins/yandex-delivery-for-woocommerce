<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Dto\PickupPoint;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Domain\Model\PickupPoint;

/** A finite provider result page. It is never silently truncated. */
final class PickupPointPage
{
    /** @var PickupPoint[] */
    private $points;

    /** @param PickupPoint[] $points */
    public function __construct(array $points)
    {
        foreach ($points as $point) {
            if (! $point instanceof PickupPoint) {
                throw new InvalidArgumentException('Pickup point pages contain only pickup points.');
            }
        }

        $this->points = array_values($points);
    }

    /** @return PickupPoint[] */
    public function getPoints(): array
    {
        return $this->points;
    }
    public function count(): int
    {
        return count($this->points);
    }

    /** @return PickupPoint[] */
    public function customerSelectablePoints(): array
    {
        return array_values(array_filter($this->points, static function (PickupPoint $point): bool {
            return $point->isCustomerSelectable();
        }));
    }
}
