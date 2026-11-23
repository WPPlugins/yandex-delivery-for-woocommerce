<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\ValueObject;

use InvalidArgumentException;

/** Exact non-negative decimal for metric conversion and aggregation on PHP 7.4. */
final class MetricAmount
{
    public const WEIGHT_FACTORS = ['g' => '1', 'kg' => '1000', 'lbs' => '453.59237', 'oz' => '28.349523125'];
    public const DIMENSION_FACTORS = ['mm' => '1', 'cm' => '10', 'm' => '1000', 'in' => '25.4', 'yd' => '914.4'];

    private string $digits;
    private int $scale;

    private function __construct(string $digits, int $scale)
    {
        $digits = ltrim($digits, '0');
        $trim = min($scale, strlen($digits) - strlen(rtrim($digits, '0')));
        $this->digits = '' === $digits ? '0' : substr($digits, 0, strlen($digits) - $trim);
        $this->scale = '' === $digits ? 0 : $scale - $trim;
    }

    public static function parse(string $value): self
    {
        if (! preg_match('/^(0|[1-9][0-9]*)(?:\.([0-9]+))?$/D', $value, $parts)) {
            throw new InvalidArgumentException('A non-negative decimal measurement is required.');
        }
        $fraction = rtrim($parts[2] ?? '', '0');

        return new self($parts[1] . $fraction, strlen($fraction));
    }

    public function hasFraction(): bool
    {
        return $this->scale > 0;
    }

    public function decimal(): string
    {
        if (0 === $this->scale) {
            return $this->digits;
        }
        $digits = str_pad($this->digits, $this->scale + 1, '0', STR_PAD_LEFT);

        return substr($digits, 0, -$this->scale) . '.' . substr($digits, -$this->scale);
    }

    public function plus(self $other): self
    {
        $scale = max($this->scale, $other->scale);
        $left = $this->digits . str_repeat('0', $scale - $this->scale);
        $right = $other->digits . str_repeat('0', $scale - $other->scale);
        $carry = 0;
        $sum = '';
        for ($i = strlen($left) - 1, $j = strlen($right) - 1; $i >= 0 || $j >= 0 || $carry; --$i, --$j) {
            $digit = $carry + ($i >= 0 ? (int) $left[$i] : 0) + ($j >= 0 ? (int) $right[$j] : 0);
            $sum .= (string) ($digit % 10);
            $carry = intdiv($digit, 10);
        }

        return new self(strrev($sum), $scale);
    }

    public function times(self $other): self
    {
        $left = $this->digits;
        $right = $other->digits;
        $digits = array_fill(0, strlen($left) + strlen($right), 0);
        for ($i = strlen($left) - 1; $i >= 0; --$i) {
            $carry = 0;
            for ($j = strlen($right) - 1; $j >= 0; --$j) {
                $index = $i + $j + 1;
                $value = $digits[$index] + (int) $left[$i] * (int) $right[$j] + $carry;
                $digits[$index] = $value % 10;
                $carry = intdiv($value, 10);
            }
            $digits[$i] = $carry;
        }

        return new self(implode('', $digits), $this->scale + $other->scale);
    }

    public function compare(self $other): int
    {
        $scale = max($this->scale, $other->scale);
        $left = $this->digits . str_repeat('0', $scale - $this->scale);
        $right = $other->digits . str_repeat('0', $scale - $other->scale);

        $left = ltrim($left, '0');
        $right = ltrim($right, '0');

        return (strlen($left) <=> strlen($right)) ?: strcmp($left, $right);
    }

    public function ceiling(): int
    {
        return $this->integer(true);
    }

    public function nearest(): int
    {
        return $this->integer(false);
    }

    private function integer(bool $roundUp): int
    {
        $parts = explode('.', $this->decimal());
        $limit = (string) PHP_INT_MAX;
        $whole = $parts[0];
        $increment = isset($parts[1]) && ($roundUp || (int) $parts[1][0] >= 5);
        if (
            strlen($whole) > strlen($limit)
            || (strlen($whole) === strlen($limit) && strcmp($whole, $limit) > 0)
            || ($increment && $whole === $limit)
        ) {
            throw new InvalidArgumentException('Parcel measurement exceeds the supported range.');
        }

        return (int) $whole + (int) $increment;
    }
}
