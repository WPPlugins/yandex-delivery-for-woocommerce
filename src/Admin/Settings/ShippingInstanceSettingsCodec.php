<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Settings;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Domain\Policy\PaymentDecision;
use Yandex\Delivery\WooCommerce\Domain\Policy\PricingPolicy;

/** Canonical codec shared by the admin form and option-read boundaries. */
final class ShippingInstanceSettingsCodec
{
    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        $defaults = [];
        foreach (SettingsSchema::shippingInstanceDefinition() as $key => $field) {
            $defaults[ $key ] = $field['default'];
        }

        return $defaults;
    }

    /** @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    public static function normalize(array $settings): array
    {
        return self::normalizeValues($settings, false);
    }

    /** @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    public static function normalizeForm(array $settings): array
    {
        return self::normalizeValues($settings, true);
    }

    /** @param mixed $value
     * @return mixed
     */
    public static function normalizeFormValue(string $key, $value)
    {
        $definition = SettingsSchema::shippingInstanceDefinition();
        if (! isset($definition[ $key ])) {
            throw new InvalidArgumentException('Unknown shipping-method instance setting.');
        }

        return self::normalizeField($key, $value, $definition[ $key ], true);
    }

    /** @param mixed $value */
    public static function displayValue(string $key, $value): string
    {
        $definition = SettingsSchema::shippingInstanceDefinition();
        if (! isset($definition[ $key ])) {
            throw new InvalidArgumentException('Unknown shipping-method instance setting.');
        }

        $field = $definition[ $key ];
        if ('money_minor_units' === $field['type'] || 'basis_points' === $field['type']) {
            return self::scaledDecimal(self::nonNegativeInteger($value, $field['maximum'] ?? PHP_INT_MAX));
        }
        if ('bounded_integer' === $field['type']) {
            return (string) self::nonNegativeInteger($value, (int) $field['maximum']);
        }

        return (string) self::normalizeField($key, $value, $field, false);
    }

    /** @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    private static function normalizeValues(array $settings, bool $formValues): array
    {
        $definition = SettingsSchema::shippingInstanceDefinition();
        if (array_diff(array_keys($settings), array_keys($definition))) {
            throw new InvalidArgumentException('Unknown shipping-method instance setting.');
        }

        $normalized = [];
        foreach ($definition as $key => $field) {
            $value = array_key_exists($key, $settings) ? $settings[ $key ] : $field['default'];
            $normalized[ $key ] = self::normalizeField($key, $value, $field, $formValues);
        }

        if (
            'no' === $normalized[ SettingsSchema::INSTANCE_POSTPAY_ENABLED ]
            && PaymentDecision::CARD_ON_RECEIPT === $normalized[ SettingsSchema::INSTANCE_DEFAULT_PAYMENT_METHOD ]
        ) {
            throw new InvalidArgumentException('Card on receipt requires postpay to be enabled.');
        }
        $minimum = $normalized[ SettingsSchema::INSTANCE_MINIMUM_PRICE_MINOR_UNITS ];
        $maximum = $normalized[ SettingsSchema::INSTANCE_MAXIMUM_PRICE_MINOR_UNITS ];
        if (0 !== $minimum && 0 !== $maximum && $minimum > $maximum) {
            throw new InvalidArgumentException('The minimum delivery price cannot exceed the maximum delivery price.');
        }

        return $normalized;
    }

    /** @param mixed $value
     * @param array<string, mixed> $field
     * @return mixed
     */
    private static function normalizeField(string $key, $value, array $field, bool $formValue)
    {
        switch ($field['type']) {
            case 'text':
                return self::instanceTitle($value);
            case 'yes_no':
                return self::yesNo($value);
            case 'payment_decision':
                return self::paymentDecision($value);
            case 'money_minor_units':
                return $formValue
                    ? self::decimalToScaledInteger($value, PHP_INT_MAX)
                    : self::nonNegativeInteger($value, PHP_INT_MAX);
            case 'basis_points':
                $maximum = (int) $field['maximum'];

                return $formValue
                    ? self::decimalToScaledInteger($value, $maximum)
                    : self::nonNegativeInteger($value, $maximum);
            case 'rounding_step':
                return self::roundingStep($value);
            case 'rounding_mode':
                return self::roundingMode($value);
            case 'bounded_integer':
                return self::nonNegativeInteger($value, (int) $field['maximum']);
        }

        throw new InvalidArgumentException('Unknown shipping-method instance setting type.');
    }

    /** @param mixed $value */
    private static function instanceTitle($value): string
    {
        if (! is_string($value)) {
            throw new InvalidArgumentException('Shipping method title must be a string.');
        }

        $value = trim($value);
        if ('' === $value || 191 < strlen($value) || preg_match('/[\x00-\x1F\x7F<>]/', $value)) {
            throw new InvalidArgumentException('Shipping method title is invalid.');
        }

        return $value;
    }

    /** @param mixed $value */
    private static function yesNo($value): string
    {
        if (true === $value || 1 === $value) {
            return 'yes';
        }
        if (false === $value || 0 === $value) {
            return 'no';
        }
        if (! is_string($value)) {
            throw new InvalidArgumentException('The checkbox setting value is invalid.');
        }

        $value = strtolower(trim($value));
        if (in_array($value, [ 'yes', '1', 'on', 'true' ], true)) {
            return 'yes';
        }
        if (in_array($value, [ 'no', '0', 'off', 'false', '' ], true)) {
            return 'no';
        }

        throw new InvalidArgumentException('The checkbox setting value is invalid.');
    }

    /** @param mixed $value */
    private static function paymentDecision($value): string
    {
        if (! is_string($value)) {
            throw new InvalidArgumentException('Default payment method must be a string.');
        }

        $value = trim($value);
        if (! in_array($value, [ PaymentDecision::PREPAID, PaymentDecision::CARD_ON_RECEIPT ], true)) {
            throw new InvalidArgumentException('Unknown default payment method.');
        }

        return $value;
    }

    /** @param mixed $value */
    private static function roundingStep($value): int
    {
        $step = self::nonNegativeInteger($value, 10000);
        if (! in_array($step, SettingsSchema::ROUNDING_STEPS_MINOR_UNITS, true)) {
            throw new InvalidArgumentException('Unsupported delivery price rounding step.');
        }

        return $step;
    }

    /** @param mixed $value */
    private static function roundingMode($value): string
    {
        if (! is_string($value)) {
            throw new InvalidArgumentException('Delivery price rounding mode must be a string.');
        }
        $value = trim($value);
        if (
            ! in_array(
                $value,
                [ PricingPolicy::ROUND_UP, PricingPolicy::ROUND_DOWN, PricingPolicy::ROUND_NEAREST ],
                true,
            )
        ) {
            throw new InvalidArgumentException('Unknown delivery price rounding mode.');
        }

        return $value;
    }

    /** @param mixed $value */
    private static function nonNegativeInteger($value, int $maximum): int
    {
        if (is_int($value)) {
            if (0 <= $value && $value <= $maximum) {
                return $value;
            }
            throw new InvalidArgumentException('The integer setting is outside the supported range.');
        }
        if (! is_string($value)) {
            throw new InvalidArgumentException('The setting must be a non-negative integer.');
        }

        $value = trim($value);
        if (! preg_match('/^(?:0|[1-9][0-9]*)$/D', $value) || self::decimalStringExceeds($value, $maximum)) {
            throw new InvalidArgumentException('The integer setting is outside the supported range.');
        }

        return (int) $value;
    }

    /** @param mixed $value */
    private static function decimalToScaledInteger($value, int $maximum): int
    {
        if (is_int($value)) {
            if (0 > $value) {
                throw new InvalidArgumentException('The setting must be a non-negative decimal.');
            }
            $value = (string) $value;
        }
        if (! is_string($value)) {
            throw new InvalidArgumentException('The setting must be a non-negative decimal string.');
        }

        $value = trim($value);
        if (false !== strpos($value, ',') && false === strpos($value, '.')) {
            $value = str_replace(',', '.', $value);
        }
        if (! preg_match('/^(0|[1-9][0-9]*)(?:\.([0-9]{1,2}))?$/D', $value, $matches)) {
            throw new InvalidArgumentException('The setting must be a non-negative decimal with at most two places.');
        }

        $fraction = isset($matches[2]) ? str_pad($matches[2], 2, '0') : '00';
        $scaled = ltrim($matches[1] . $fraction, '0');
        $scaled = '' === $scaled ? '0' : $scaled;
        if (self::decimalStringExceeds($scaled, $maximum)) {
            throw new InvalidArgumentException('The decimal setting is outside the supported range.');
        }

        return (int) $scaled;
    }

    private static function decimalStringExceeds(string $value, int $maximum): bool
    {
        $limit = (string) $maximum;

        return strlen($value) > strlen($limit)
            || (strlen($value) === strlen($limit) && 0 < strcmp($value, $limit));
    }

    private static function scaledDecimal(int $value): string
    {
        $whole = intdiv($value, 100);
        $fraction = $value % 100;
        if (0 === $fraction) {
            return (string) $whole;
        }

        $decimalFraction = 0 === $fraction % 10
            ? (string) intdiv($fraction, 10)
            : sprintf('%02d', $fraction);

        return (string) $whole . '.' . $decimalFraction;
    }
}
