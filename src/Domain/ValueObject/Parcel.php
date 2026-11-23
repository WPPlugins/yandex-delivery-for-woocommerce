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

    /** @var MetricAmount[] */
    private array $exact = [];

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

    public static function measured(
        MetricAmount $length,
        MetricAmount $width,
        MetricAmount $height,
        MetricAmount $weight
    ): self {
        $parcel = new self($length->ceiling(), $width->ceiling(), $height->ceiling(), $weight->ceiling());
        $measurements = [
            'length_mm' => $length,
            'width_mm' => $width,
            'height_mm' => $height,
            'weight_grams' => $weight,
        ];
        foreach ($measurements as $key => $amount) {
            if ($amount->hasFraction()) {
                $parcel->exact[$key] = $amount;
            }
        }

        return $parcel;
    }

    /** @return array<string,int|string> Fractional line measurements survive checkout-to-order drift checks. */
    public function lineMeasurements(): array
    {
        $values = [
            'length_mm' => $this->lengthMillimeters,
            'width_mm' => $this->widthMillimeters,
            'height_mm' => $this->heightMillimeters,
            'weight_grams' => $this->weightGrams,
        ];
        foreach ($this->exact as $key => $amount) {
            $values[$key] = $amount->decimal();
        }

        return $values;
    }

    public function shortestSide(): MetricAmount
    {
        $shortest = $this->exact['length_mm'] ?? MetricAmount::parse((string) $this->lengthMillimeters);
        foreach (['width_mm' => $this->widthMillimeters, 'height_mm' => $this->heightMillimeters] as $key => $mm) {
            $side = $this->exact[$key] ?? MetricAmount::parse((string) $mm);
            if ($side->compare($shortest) < 0) {
                $shortest = $side;
            }
        }

        return $shortest;
    }

    public function exactWeight(): MetricAmount
    {
        return $this->exact['weight_grams'] ?? MetricAmount::parse((string) $this->weightGrams);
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
