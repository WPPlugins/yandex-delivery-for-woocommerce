<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Dto\CourierPickup;

use InvalidArgumentException;
use OverflowException;

/** Exact positive physical evidence for one frozen pickup parcel. */
final class PickupParcelSnapshot
{
    /** @var int */ private $lengthMillimeters;
    /** @var int */ private $widthMillimeters;
    /** @var int */ private $heightMillimeters;
    /** @var int */ private $weightGrams;
    /** @var int */ private $volumeCubicMillimeters;

    public function __construct(
        int $lengthMillimeters,
        int $widthMillimeters,
        int $heightMillimeters,
        int $weightGrams
    ) {
        foreach ([ $lengthMillimeters, $widthMillimeters, $heightMillimeters, $weightGrams ] as $value) {
            if (1 > $value) {
                throw new InvalidArgumentException('Pickup parcel dimensions and weight must be positive.');
            }
        }

        $area = self::multiply($lengthMillimeters, $widthMillimeters);
        $this->volumeCubicMillimeters = self::multiply($area, $heightMillimeters);
        $this->lengthMillimeters = $lengthMillimeters;
        $this->widthMillimeters  = $widthMillimeters;
        $this->heightMillimeters = $heightMillimeters;
        $this->weightGrams       = $weightGrams;
    }

    public function lengthMillimeters(): int
    {
        return $this->lengthMillimeters;
    }

    public function widthMillimeters(): int
    {
        return $this->widthMillimeters;
    }

    public function heightMillimeters(): int
    {
        return $this->heightMillimeters;
    }

    public function weightGrams(): int
    {
        return $this->weightGrams;
    }

    public function volumeCubicMillimeters(): int
    {
        return $this->volumeCubicMillimeters;
    }

    /** @return array{int,int,int,int} */
    public function canonicalSortKey(): array
    {
        return [
            $this->lengthMillimeters,
            $this->widthMillimeters,
            $this->heightMillimeters,
            $this->weightGrams,
        ];
    }

    /** @return array{length_mm:int,width_mm:int,height_mm:int,weight_g:int} */
    public function toCanonicalArray(): array
    {
        return [
            'length_mm' => $this->lengthMillimeters,
            'width_mm'  => $this->widthMillimeters,
            'height_mm' => $this->heightMillimeters,
            'weight_g'  => $this->weightGrams,
        ];
    }

    private static function multiply(int $left, int $right): int
    {
        if ($left > intdiv(PHP_INT_MAX, $right)) {
            throw new OverflowException('Pickup parcel volume exceeds the supported integer range.');
        }

        return $left * $right;
    }
}
