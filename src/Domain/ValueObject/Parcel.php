<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\ValueObject;

use InvalidArgumentException;

/**
 * A parcel with explicit metric dimensions and weight.
 */
final class Parcel
{
    /** @var int */
    private $lengthMillimeters;

    /** @var int */
    private $widthMillimeters;

    /** @var int */
    private $heightMillimeters;

    /** @var int */
    private $weightGrams;

    public function __construct(
        int $lengthMillimeters,
        int $widthMillimeters,
        int $heightMillimeters,
        int $weightGrams
    ) {
        if (0 >= $lengthMillimeters || 0 >= $widthMillimeters || 0 >= $heightMillimeters) {
            throw new InvalidArgumentException('Parcel dimensions must be positive.');
        }

        if (0 >= $weightGrams) {
            throw new InvalidArgumentException('Parcel weight must be positive.');
        }

        $this->lengthMillimeters = $lengthMillimeters;
        $this->widthMillimeters  = $widthMillimeters;
        $this->heightMillimeters = $heightMillimeters;
        $this->weightGrams       = $weightGrams;
    }

    public function getLengthMillimeters(): int
    {
        return $this->lengthMillimeters;
    }

    public function getWidthMillimeters(): int
    {
        return $this->widthMillimeters;
    }

    public function getHeightMillimeters(): int
    {
        return $this->heightMillimeters;
    }

    public function getWeightGrams(): int
    {
        return $this->weightGrams;
    }
}
