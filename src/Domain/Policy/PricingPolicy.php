<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Policy;

use InvalidArgumentException;
use OverflowException;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\MoneyRUB;

/** Applies the complete customer-price chain using integer minor units only. */
final class PricingPolicy
{
    private const BASIS_POINTS_PER_WHOLE = 10000;

    public const MAX_PERCENTAGE_MARKUP_BASIS_POINTS = 100000;

    public const ROUND_DOWN    = 'down';
    public const ROUND_UP      = 'up';
    public const ROUND_NEAREST = 'nearest';

    /** @var int */
    private $percentageMarkupBasisPoints;

    /** @var int */
    private $fixedMarkupMinorUnits;

    /** @var int */
    private $roundingStepMinorUnits;

    /** @var string */
    private $roundingMode;

    /** @var int */
    private $minimumPriceMinorUnits;

    /** @var int */
    private $maximumPriceMinorUnits;

    public function __construct(
        int $percentageMarkupBasisPoints,
        int $fixedMarkupMinorUnits,
        int $roundingStepMinorUnits,
        string $roundingMode,
        int $minimumPriceMinorUnits,
        int $maximumPriceMinorUnits
    ) {
        if (
            0 > $percentageMarkupBasisPoints
            || self::MAX_PERCENTAGE_MARKUP_BASIS_POINTS < $percentageMarkupBasisPoints
        ) {
            throw new InvalidArgumentException('Percentage markup is outside the supported range.');
        }
        if (0 > $fixedMarkupMinorUnits || 0 > $minimumPriceMinorUnits || 0 > $maximumPriceMinorUnits) {
            throw new InvalidArgumentException('Pricing amounts cannot be negative.');
        }
        if (! in_array($roundingStepMinorUnits, [ 0, 100, 500, 1000, 5000, 10000 ], true)) {
            throw new InvalidArgumentException('Unsupported RUB rounding step.');
        }
        if (! in_array($roundingMode, [ self::ROUND_DOWN, self::ROUND_UP, self::ROUND_NEAREST ], true)) {
            throw new InvalidArgumentException('Unknown rounding mode.');
        }
        if (
            0 !== $minimumPriceMinorUnits
            && 0 !== $maximumPriceMinorUnits
            && $minimumPriceMinorUnits > $maximumPriceMinorUnits
        ) {
            throw new InvalidArgumentException('Minimum price cannot exceed maximum price.');
        }

        $this->percentageMarkupBasisPoints = $percentageMarkupBasisPoints;
        $this->fixedMarkupMinorUnits       = $fixedMarkupMinorUnits;
        $this->roundingStepMinorUnits      = $roundingStepMinorUnits;
        $this->roundingMode                = $roundingMode;
        $this->minimumPriceMinorUnits      = $minimumPriceMinorUnits;
        $this->maximumPriceMinorUnits      = $maximumPriceMinorUnits;
    }

    public function calculate(MoneyRUB $rawPrice, bool $freeShippingApplied): PricingDecision
    {
        $rawMinorUnits = $rawPrice->getMinorUnits();
        if ($freeShippingApplied) {
            return $this->decision($rawMinorUnits, 0, 0, 0, 0, 0, true, false, false);
        }

        $percentageMarkup = $this->percentageMarkup($rawMinorUnits);
        $afterPercentage  = self::safeAdd($rawMinorUnits, $percentageMarkup);
        $afterFixed       = self::safeAdd($afterPercentage, $this->fixedMarkupMinorUnits);
        $rounded          = $this->round($afterFixed);
        $minimumApplied   = 0 !== $this->minimumPriceMinorUnits && $rounded < $this->minimumPriceMinorUnits;
        $afterMinimum     = $minimumApplied ? $this->minimumPriceMinorUnits : $rounded;
        $maximumApplied   = 0 !== $this->maximumPriceMinorUnits && $afterMinimum > $this->maximumPriceMinorUnits;
        $final            = $maximumApplied ? $this->maximumPriceMinorUnits : $afterMinimum;

        return $this->decision(
            $rawMinorUnits,
            $percentageMarkup,
            $afterPercentage,
            $afterFixed,
            $rounded,
            $afterMinimum,
            false,
            $minimumApplied,
            $maximumApplied,
            $final,
        );
    }

    private function percentageMarkup(int $rawMinorUnits): int
    {
        if (0 === $rawMinorUnits || 0 === $this->percentageMarkupBasisPoints) {
            return 0;
        }

        $whole = self::safeMultiply(
            intdiv($rawMinorUnits, self::BASIS_POINTS_PER_WHOLE),
            $this->percentageMarkupBasisPoints,
        );
        $remainderProduct = ($rawMinorUnits % self::BASIS_POINTS_PER_WHOLE)
            * $this->percentageMarkupBasisPoints;
        $remainder = intdiv(
            $remainderProduct + intdiv(self::BASIS_POINTS_PER_WHOLE, 2),
            self::BASIS_POINTS_PER_WHOLE,
        );

        return self::safeAdd($whole, $remainder);
    }

    private function round(int $minorUnits): int
    {
        if (0 === $this->roundingStepMinorUnits) {
            return $minorUnits;
        }
        $remainder = $minorUnits % $this->roundingStepMinorUnits;
        if (0 === $remainder) {
            return $minorUnits;
        }
        $down = $minorUnits - $remainder;
        if (self::ROUND_DOWN === $this->roundingMode) {
            return $down;
        }
        if (self::ROUND_UP === $this->roundingMode) {
            return self::safeAdd($down, $this->roundingStepMinorUnits);
        }

        return $remainder >= intdiv($this->roundingStepMinorUnits, 2)
            ? self::safeAdd($down, $this->roundingStepMinorUnits)
            : $down;
    }

    private function decision(
        int $raw,
        int $percentageMarkup,
        int $afterPercentage,
        int $afterFixed,
        int $rounded,
        int $afterMinimum,
        bool $freeShippingApplied,
        bool $minimumApplied,
        bool $maximumApplied,
        int $final = 0
    ): PricingDecision {
        return new PricingDecision(
            MoneyRUB::fromMinorUnits($final),
            [
                'raw_price_minor_units'              => $raw,
                'free_shipping_applied'              => $freeShippingApplied,
                'percentage_markup_basis_points'     => $this->percentageMarkupBasisPoints,
                'percentage_markup_minor_units'      => $percentageMarkup,
                'price_after_percentage_minor_units' => $afterPercentage,
                'fixed_markup_minor_units'            => $this->fixedMarkupMinorUnits,
                'price_after_fixed_minor_units'       => $afterFixed,
                'rounding_step_minor_units'           => $this->roundingStepMinorUnits,
                'rounding_mode'                       => $this->roundingMode,
                'rounded_price_minor_units'           => $rounded,
                'minimum_price_minor_units'           => $this->minimumPriceMinorUnits,
                'minimum_applied'                     => $minimumApplied,
                'price_after_minimum_minor_units'     => $afterMinimum,
                'maximum_price_minor_units'           => $this->maximumPriceMinorUnits,
                'maximum_applied'                     => $maximumApplied,
                'final_price_minor_units'             => $final,
            ],
        );
    }

    private static function safeAdd(int $left, int $right): int
    {
        if ($left > PHP_INT_MAX - $right) {
            throw new OverflowException('Pricing policy integer arithmetic overflow.');
        }

        return $left + $right;
    }

    private static function safeMultiply(int $left, int $right): int
    {
        if (0 !== $right && $left > intdiv(PHP_INT_MAX, $right)) {
            throw new OverflowException('Pricing policy integer arithmetic overflow.');
        }

        return $left * $right;
    }
}
