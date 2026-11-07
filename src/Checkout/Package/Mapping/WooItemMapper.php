<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Checkout\Package\Mapping;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\MoneyRUB;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\Parcel;

/**
 * Converts the public data of WooCommerce cart lines into delivery data.
 *
 * This class intentionally does not type-hint WC_Product: production can pass
 * WooCommerce products while focused tests and asynchronous callers only need
 * the same public getter contract.
 */
final class WooItemMapper
{
    /** @var string */
    private $weightUnit;

    /** @var string */
    private $dimensionUnit;

    /** @var int */
    private $priceDecimals;

    /** @var array<string,int> */
    private $physicalFallback;

    /** @var bool */
    private $fittingRequired;

    /** @var bool */
    private $partialRefusalRequired;

    /** @param array<string,string|bool> $physicalFallback */
    public function __construct(
        string $weightUnit = 'kg',
        string $dimensionUnit = 'cm',
        int $priceDecimals = 2,
        array $physicalFallback = [],
        bool $fittingRequired = false,
        bool $partialRefusalRequired = false
    ) {
        if (0 > $priceDecimals) {
            throw new InvalidArgumentException('Price decimals cannot be negative.');
        }

        $this->weightUnit    = strtolower(trim($weightUnit));
        $this->dimensionUnit = strtolower(trim($dimensionUnit));
        $this->priceDecimals = $priceDecimals;
        $this->physicalFallback = $this->normalizeFallback($physicalFallback);
        $this->fittingRequired = $fittingRequired;
        $this->partialRefusalRequired = $partialRefusalRequired;
    }

    /**
     * @param array<string, mixed> $package A WooCommerce shipping package.
     */
    public function map(array $package): MappedPackage
    {
        $contents = $package['contents'] ?? [];
        if (! is_array($contents)) {
            throw new InvalidArgumentException('WooCommerce package contents must be an array.');
        }

        $items = [];
        foreach ($contents as $line) {
            if (! is_array($line)) {
                throw new InvalidArgumentException('WooCommerce package lines must be arrays.');
            }

            $items[] = $this->mapLine($line);
        }

        return new MappedPackage($items, $this->fittingRequired, $this->partialRefusalRequired);
    }

    /**
     * @param array<string, mixed> $line
     */
    private function mapLine(array $line): MappedItem
    {
        $product  = $line['data'] ?? null;
        $quantity = $this->quantity($line['quantity'] ?? null);

        if (! is_object($product)) {
            throw new InvalidArgumentException('WooCommerce package line product is required.');
        }

        $shippable = $this->isShippable($product);
        $fallbackApplied = false;
        $parcel    = $shippable ? $this->parcel($product, $quantity, $fallbackApplied) : null;

        return new MappedItem(
            $this->productString($product, 'get_sku'),
            $this->requiredProductString($product, 'get_name'),
            $this->productType($product, $line),
            $quantity,
            $this->money($line['line_total'] ?? 0),
            $this->tax($line),
            $shippable,
            $parcel,
            $fallbackApplied,
        );
    }

    private function isShippable(object $product): bool
    {
        if (method_exists($product, 'is_virtual') && $product->is_virtual()) {
            return false;
        }

        return ! method_exists($product, 'needs_shipping') || (bool) $product->needs_shipping();
    }

    /**
     * @param array<string, mixed> $line
     */
    private function productType(object $product, array $line): string
    {
        if (! empty($line['variation_id']) || (method_exists($product, 'is_type') && $product->is_type('variation'))) {
            return 'variation';
        }

        $type = $this->productString($product, 'get_type');

        return '' === $type ? 'simple' : $type;
    }

    private function parcel(object $product, int $quantity, bool &$fallbackApplied): ?Parcel
    {
        $length = $this->measurement($this->productString($product, 'get_length'), $this->dimensionFactor());
        $width  = $this->measurement($this->productString($product, 'get_width'), $this->dimensionFactor());
        $height = $this->measurement($this->productString($product, 'get_height'), $this->dimensionFactor());
        $weight = $this->measurement($this->productString($product, 'get_weight'), $this->weightFactor());

        foreach ([ 'length', 'width', 'height', 'weight' ] as $measurement) {
            if (null === ${$measurement} && isset($this->physicalFallback[ $measurement ])) {
                ${$measurement} = $this->physicalFallback[ $measurement ];
                $fallbackApplied = true;
            }
        }

        if (null === $length || null === $width || null === $height || null === $weight) {
            return null;
        }

        return new Parcel($length, $width, $height, $weight * $quantity);
    }

    /**
     * @param array<string,string|bool> $fallback
     * @return array<string,int>
     */
    private function normalizeFallback(array $fallback): array
    {
        if ([] === $fallback || false === ($fallback['enabled'] ?? false)) {
            return [];
        }
        $keys = [ 'enabled', 'weight', 'length', 'width', 'height', 'weight_unit', 'dimension_unit' ];
        if (array_diff(array_keys($fallback), $keys) || array_diff($keys, array_keys($fallback))) {
            throw new InvalidArgumentException('Product physical fallback has an invalid shape.');
        }
        if (true !== $fallback['enabled']) {
            throw new InvalidArgumentException('Product physical fallback enabled value is invalid.');
        }
        foreach ([ 'weight', 'length', 'width', 'height', 'weight_unit', 'dimension_unit' ] as $key) {
            if (! is_string($fallback[ $key ])) {
                throw new InvalidArgumentException('Product physical fallback value is invalid.');
            }
        }
        $weightValue = (string) $fallback['weight'];
        $lengthValue = (string) $fallback['length'];
        $widthValue = (string) $fallback['width'];
        $heightValue = (string) $fallback['height'];
        $weightUnit = (string) $fallback['weight_unit'];
        $dimensionUnit = (string) $fallback['dimension_unit'];
        $weightFactor = $this->unitFactor(
            [
                'g' => [ 1, 1 ],
                'kg' => [ 1000, 1 ],
                'lbs' => [ 45359237, 100000 ],
                'oz' => [ 28349523125, 1000000000 ],
            ],
            $weightUnit,
            'fallback weight',
        );
        $dimensionFactor = $this->unitFactor(
            [ 'mm' => [ 1, 1 ], 'cm' => [ 10, 1 ], 'm' => [ 1000, 1 ], 'in' => [ 127, 5 ], 'yd' => [ 4572, 5 ] ],
            $dimensionUnit,
            'fallback dimension',
        );
        $weight = $this->measurement($weightValue, $weightFactor);
        $length = $this->measurement($lengthValue, $dimensionFactor);
        $width = $this->measurement($widthValue, $dimensionFactor);
        $height = $this->measurement($heightValue, $dimensionFactor);
        if (null === $weight || null === $length || null === $width || null === $height) {
            throw new InvalidArgumentException('Product physical fallback measurements must be positive.');
        }

        return [ 'weight' => $weight, 'length' => $length, 'width' => $width, 'height' => $height ];
    }

    /** @return array{int,int} */
    private function dimensionFactor(): array
    {
        $factors = [
            'mm' => [ 1, 1 ],
            'cm' => [ 10, 1 ],
            'm'  => [ 1000, 1 ],
            'in' => [ 127, 5 ],
            'yd' => [ 4572, 5 ],
        ];

        return $this->unitFactor($factors, $this->dimensionUnit, 'dimension');
    }

    /** @return array{int,int} */
    private function weightFactor(): array
    {
        $factors = [
            'g'   => [ 1, 1 ],
            'kg'  => [ 1000, 1 ],
            'lbs' => [ 45359237, 100000 ],
            'oz'  => [ 28349523125, 1000000000 ],
        ];

        return $this->unitFactor($factors, $this->weightUnit, 'weight');
    }

    /**
     * @param array<string,array{int,int}> $factors
     * @return array{int,int}
     */
    private function unitFactor(array $factors, string $unit, string $kind): array
    {
        if (! isset($factors[ $unit ])) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception data is internal; presentation adapters escape output.
            throw new InvalidArgumentException(sprintf('Unsupported WooCommerce %s unit "%s".', $kind, $unit));
        }

        return $factors[ $unit ];
    }

    /**
     * @param array<int, int> $factor A positive numerator and denominator.
     */
    private function measurement(string $value, array $factor): ?int
    {
        if ('' === trim($value)) {
            return null;
        }

        list($digits, $scale) = $this->decimalParts($value);
        $numerator              = $digits * $factor[0];
        $denominator            = (10 ** $scale) * $factor[1];
        $result                 = intdiv($numerator, $denominator);
        $remainder              = $numerator % $denominator;

        if (0 !== $remainder && $remainder * 2 >= $denominator) {
            ++$result;
        }

        return 0 < $result ? $result : null;
    }

    /** @param mixed $value */
    private function money($value): MoneyRUB
    {
        list($digits, $scale) = $this->decimalParts($this->scalarString($value, 'Money value'));

        if ($scale <= $this->priceDecimals) {
            $minorUnits = $digits * (10 ** ($this->priceDecimals - $scale));
        } else {
            $divisor    = 10 ** ($scale - $this->priceDecimals);
            $minorUnits = intdiv($digits, $divisor);
            $remainder  = $digits % $divisor;
            if (0 !== $remainder && $remainder * 2 >= $divisor) {
                ++$minorUnits;
            }
        }

        return MoneyRUB::fromMinorUnits($minorUnits);
    }

    /**
     * @param array<string, mixed> $line
     */
    private function tax(array $line): MoneyRUB
    {
        if (array_key_exists('line_tax', $line)) {
            return $this->money($line['line_tax']);
        }

        $taxData = $line['line_tax_data']['total'] ?? [];
        if (! is_array($taxData)) {
            return MoneyRUB::zero();
        }

        $tax = MoneyRUB::zero();
        foreach ($taxData as $amount) {
            $tax = $tax->add($this->money($amount));
        }

        return $tax;
    }

    /** @param mixed $quantity */
    private function quantity($quantity): int
    {
        if (! is_int($quantity) && ! (is_string($quantity) && ctype_digit($quantity))) {
            throw new InvalidArgumentException('WooCommerce package quantity must be a positive integer.');
        }

        $quantity = (int) $quantity;
        if (0 >= $quantity) {
            throw new InvalidArgumentException('WooCommerce package quantity must be a positive integer.');
        }

        return $quantity;
    }

    private function productString(object $product, string $method): string
    {
        if (! method_exists($product, $method)) {
            return '';
        }

        return $this->scalarString($product->{$method}(), 'WooCommerce product value');
    }

    private function requiredProductString(object $product, string $method): string
    {
        $value = $this->productString($product, $method);
        if ('' === trim($value)) {
            throw new InvalidArgumentException('WooCommerce product name is required.');
        }

        return $value;
    }

    /** @param mixed $value */
    private function scalarString($value, string $label): string
    {
        if (! is_scalar($value) && null !== $value) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception data is internal; presentation adapters escape output.
            throw new InvalidArgumentException($label . ' must be scalar.');
        }

        return null === $value ? '' : (string) $value;
    }

    /**
     * @return array{0: int, 1: int} Absolute digits and decimal scale.
     */
    private function decimalParts(string $value): array
    {
        $value = trim($value);
        if (! preg_match('/^(?:0|[1-9][0-9]*)(?:\.([0-9]+))?$/', $value, $matches)) {
            throw new InvalidArgumentException('A non-negative decimal value is required.');
        }

        $parts  = explode('.', $value, 2);
        $digits = (int) ($parts[0] . ($parts[1] ?? ''));
        $scale  = isset($matches[1]) ? strlen($matches[1]) : 0;

        return [ (int) $digits, $scale ];
    }
}
