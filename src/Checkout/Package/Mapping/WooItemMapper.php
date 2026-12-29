<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Checkout\Package\Mapping;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\MetricAmount;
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
    private const RUB_DECIMALS = 2;

    /** @var string */
    private $weightUnit;

    /** @var string */
    private $dimensionUnit;

    /** @var array<string,MetricAmount> */
    private $physicalFallback;

    /** @var bool */
    private $fittingRequired;

    /** @var bool */
    private $partialRefusalRequired;

    /** @param array<string,string|bool> $physicalFallback */
    public function __construct(
        string $weightUnit = 'kg',
        string $dimensionUnit = 'cm',
        array $physicalFallback = [],
        bool $fittingRequired = false,
        bool $partialRefusalRequired = false
    ) {
        $this->weightUnit    = strtolower(trim($weightUnit));
        $this->dimensionUnit = strtolower(trim($dimensionUnit));
        $this->physicalFallback = $this->normalizeFallback($physicalFallback);
        $this->fittingRequired = $fittingRequired;
        $this->partialRefusalRequired = $partialRefusalRequired;
    }

    /**
     * @param array<string, mixed> $package A WooCommerce shipping package.
     */
    public function map(array $package, bool $legacyMeasurements = false): MappedPackage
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

            $items[] = $this->mapLine($line, $legacyMeasurements);
        }

        return new MappedPackage($items, $this->fittingRequired, $this->partialRefusalRequired);
    }

    /**
     * @param array<string, mixed> $line
     */
    private function mapLine(array $line, bool $legacyMeasurements): MappedItem
    {
        $product  = $line['data'] ?? null;
        $quantity = $this->quantity($line['quantity'] ?? null);

        if (! is_object($product)) {
            throw new InvalidArgumentException('WooCommerce package line product is required.');
        }

        $shippable = $this->isShippable($product);
        $fallbackApplied = false;
        $presentMeasurements = [];
        $parcel    = $shippable ? $this->parcel(
            $product,
            $quantity,
            $fallbackApplied,
            $legacyMeasurements,
            $presentMeasurements,
        ) : null;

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
            $presentMeasurements,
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

    /** @param array<string,string> $presentMeasurements */
    private function parcel(
        object $product,
        int $quantity,
        bool &$fallbackApplied,
        bool $legacy,
        array &$presentMeasurements
    ): ?Parcel {
        $dimensionFactor = $this->unitFactor(MetricAmount::DIMENSION_FACTORS, $this->dimensionUnit, 'dimension');
        $weightFactor = $this->unitFactor(MetricAmount::WEIGHT_FACTORS, $this->weightUnit, 'weight');
        $length = $this->measurement($this->productString($product, 'get_length'), $dimensionFactor);
        $width = $this->measurement($this->productString($product, 'get_width'), $dimensionFactor);
        $height = $this->measurement($this->productString($product, 'get_height'), $dimensionFactor);
        $weight = $this->measurement($this->productString($product, 'get_weight'), $weightFactor);

        foreach ([ 'length', 'width', 'height', 'weight' ] as $measurement) {
            if ($legacy && null !== ${$measurement} && 0 === ${$measurement}->nearest()) {
                ${$measurement} = null;
            }
            if (null === ${$measurement} && isset($this->physicalFallback[ $measurement ])) {
                ${$measurement} = $this->physicalFallback[ $measurement ];
                $fallbackApplied = true;
            }
        }

        $count = MetricAmount::parse((string) $quantity);
        if (null === $length || null === $width || null === $height || null === $weight) {
            foreach (['length_mm' => $length, 'width_mm' => $width, 'height_mm' => $height] as $key => $value) {
                if (null !== $value) {
                    $presentMeasurements[$key] = $legacy ? (string) $value->nearest() : $value->decimal();
                }
            }
            if (null !== $weight) {
                $presentMeasurements['weight_grams'] = $legacy
                    ? (string) MetricAmount::parse((string) $weight->nearest())->times($count)->ceiling()
                    : $weight->times($count)->decimal();
            }

            return null;
        }

        if ($legacy) {
            $grams = MetricAmount::parse((string) $weight->nearest())->times($count)->ceiling();

            return new Parcel($length->nearest(), $width->nearest(), $height->nearest(), $grams);
        }

        return Parcel::measured($length, $width, $height, $weight->times($count));
    }

    /**
     * @param array<string,string|bool> $fallback
     * @return array<string,MetricAmount>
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
        $weightFactor = $this->unitFactor(MetricAmount::WEIGHT_FACTORS, $weightUnit, 'fallback weight');
        $dimensionFactor = $this->unitFactor(MetricAmount::DIMENSION_FACTORS, $dimensionUnit, 'fallback dimension');
        $weight = $this->measurement($weightValue, $weightFactor);
        $length = $this->measurement($lengthValue, $dimensionFactor);
        $width = $this->measurement($widthValue, $dimensionFactor);
        $height = $this->measurement($heightValue, $dimensionFactor);
        if (null === $weight || null === $length || null === $width || null === $height) {
            throw new InvalidArgumentException('Product physical fallback measurements must be positive.');
        }

        return [ 'weight' => $weight, 'length' => $length, 'width' => $width, 'height' => $height ];
    }

    /** @param array<string,string> $factors */
    private function unitFactor(array $factors, string $unit, string $kind): string
    {
        if (! isset($factors[$unit])) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The exception identifies invalid configuration.
            throw new InvalidArgumentException(sprintf('Unsupported WooCommerce %s unit "%s".', $kind, $unit));
        }

        return $factors[$unit];
    }

    private function measurement(string $value, string $factor): ?MetricAmount
    {
        $value = trim($value);
        if ('' === $value) {
            return null;
        }
        $amount = MetricAmount::parse($value)->times(MetricAmount::parse($factor));

        return '0' === $amount->decimal() ? null : $amount;
    }

    /** @param mixed $value */
    private function money($value): MoneyRUB
    {
        list($digits, $scale) = $this->decimalParts($this->scalarString($value, 'Money value'));

        if ($scale <= self::RUB_DECIMALS) {
            $minorUnits = $digits * (10 ** (self::RUB_DECIMALS - $scale));
        } else {
            $divisor    = 10 ** ($scale - self::RUB_DECIMALS);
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
