<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Settings;

use InvalidArgumentException;

/** Strict codec for the complete, site or instance owned delivery profile. */
final class DeliveryProfileCodec
{
    public const SCHEMA_VERSION = 1;

    /** @return array<string,mixed> */
    public static function defaults(): array
    {
        $shipping = ShippingInstanceSettingsCodec::defaults();
        unset($shipping[ SettingsSchema::INSTANCE_TITLE ]);

        return [
            'schema_version' => self::SCHEMA_VERSION,
            'shipping' => $shipping,
            'product_physical_fallback' => [
                'enabled' => false,
                'weight' => '1',
                'length' => '10',
                'width' => '10',
                'height' => '10',
                'weight_unit' => 'kg',
                'dimension_unit' => 'cm',
            ],
            'item_services' => [
                'fitting' => false,
                'particular_items_refuse' => false,
            ],
        ];
    }

    /**
     * Normalize one complete persisted profile. Missing and unknown fields are
     * rejected so an override can never become a field-by-field merge.
     *
     * @param array<string,mixed> $profile
     * @return array<string,mixed>
     */
    public static function normalize(array $profile): array
    {
        self::requireExactKeys(
            $profile,
            [ 'schema_version', 'shipping', 'product_physical_fallback', 'item_services' ],
        );
        if (! is_int($profile['schema_version']) || self::SCHEMA_VERSION !== $profile['schema_version']) {
            throw new InvalidArgumentException('Delivery profile schema version is unsupported.');
        }
        if (! is_array($profile['shipping'])) {
            throw new InvalidArgumentException('Delivery profile shipping settings must be a map.');
        }

        if (! array_key_exists(SettingsSchema::INSTANCE_COMBINE_ORDER_ITEMS, $profile['shipping'])) {
            $profile['shipping'][ SettingsSchema::INSTANCE_COMBINE_ORDER_ITEMS ] =
                SettingsSchema::shippingInstanceDefaults()[ SettingsSchema::INSTANCE_COMBINE_ORDER_ITEMS ];
        }
        $shippingKeys = self::shippingKeys();
        self::requireExactKeys($profile['shipping'], $shippingKeys);
        $normalizedShipping = ShippingInstanceSettingsCodec::normalize(
            [ SettingsSchema::INSTANCE_TITLE => 'Yandex Delivery' ] + $profile['shipping'],
        );
        unset($normalizedShipping[ SettingsSchema::INSTANCE_TITLE ]);

        return [
            'schema_version' => self::SCHEMA_VERSION,
            'shipping' => $normalizedShipping,
            'product_physical_fallback' => self::physicalFallback($profile['product_physical_fallback']),
            'item_services' => self::itemServices($profile['item_services']),
        ];
    }

    /** @return string[] */
    public static function shippingKeys(): array
    {
        return array_values(
            array_filter(
                array_keys(SettingsSchema::shippingInstanceDefinition()),
                static function (string $key): bool {
                    return SettingsSchema::INSTANCE_TITLE !== $key;
                },
            ),
        );
    }

    /**
     * @param mixed $value
     * @return array<string, string|bool>
     */
    private static function physicalFallback($value): array
    {
        if (! is_array($value)) {
            throw new InvalidArgumentException('Product physical fallback must be a map.');
        }
        self::requireExactKeys(
            $value,
            [ 'enabled', 'weight', 'length', 'width', 'height', 'weight_unit', 'dimension_unit' ],
        );
        if (! is_bool($value['enabled'])) {
            throw new InvalidArgumentException('Product physical fallback enabled value must be boolean.');
        }
        if (
            ! is_string($value['weight_unit'])
            || ! in_array($value['weight_unit'], [ 'g', 'kg', 'lbs', 'oz' ], true)
        ) {
            throw new InvalidArgumentException('Product physical fallback weight unit is unsupported.');
        }
        if (
            ! is_string($value['dimension_unit'])
            || ! in_array($value['dimension_unit'], [ 'mm', 'cm', 'm', 'in', 'yd' ], true)
        ) {
            throw new InvalidArgumentException('Product physical fallback dimension unit is unsupported.');
        }

        $weightFactors = [
            'g' => [ 1, 1 ],
            'kg' => [ 1000, 1 ],
            'lbs' => [ 45359237, 100000 ],
            'oz' => [ 28349523125, 1000000000 ],
        ];
        $dimensionFactors = [
            'mm' => [ 1, 1 ],
            'cm' => [ 10, 1 ],
            'm' => [ 1000, 1 ],
            'in' => [ 127, 5 ],
            'yd' => [ 4572, 5 ],
        ];

        return [
            'enabled' => $value['enabled'],
            'weight' => self::measurement($value['weight'], $weightFactors[ $value['weight_unit'] ], 100000000),
            'length' => self::measurement($value['length'], $dimensionFactors[ $value['dimension_unit'] ], 10000000),
            'width' => self::measurement($value['width'], $dimensionFactors[ $value['dimension_unit'] ], 10000000),
            'height' => self::measurement($value['height'], $dimensionFactors[ $value['dimension_unit'] ], 10000000),
            'weight_unit' => $value['weight_unit'],
            'dimension_unit' => $value['dimension_unit'],
        ];
    }

    /**
     * @param mixed $value
     * @return array{fitting: bool, particular_items_refuse: bool}
     */
    private static function itemServices($value): array
    {
        if (! is_array($value)) {
            throw new InvalidArgumentException('Item services must be a map.');
        }
        self::requireExactKeys($value, [ 'fitting', 'particular_items_refuse' ]);
        if (! is_bool($value['fitting']) || ! is_bool($value['particular_items_refuse'])) {
            throw new InvalidArgumentException('Item service values must be boolean.');
        }

        return [
            'fitting' => $value['fitting'],
            'particular_items_refuse' => $value['particular_items_refuse'],
        ];
    }

    /**
     * @param mixed $value
     * @param array{int, int} $factor
     */
    private static function measurement($value, array $factor, int $maximumCanonical): string
    {
        if (! is_string($value) || ! preg_match('/^(?:0|[1-9][0-9]*)(?:\.[0-9]{1,6})?$/D', $value)) {
            throw new InvalidArgumentException('Product physical fallback measurement is invalid.');
        }
        $parts = explode('.', $value, 2);
        $digits = $parts[0] . ($parts[1] ?? '');
        if (15 < strlen($digits)) {
            throw new InvalidArgumentException('Product physical fallback measurement is outside its permitted range.');
        }
        $integer = (int) $digits;
        if ($integer > intdiv(PHP_INT_MAX, $factor[0])) {
            throw new InvalidArgumentException('Product physical fallback measurement is outside its permitted range.');
        }
        $denominator = (10 ** strlen($parts[1] ?? '')) * $factor[1];
        $canonical = intdiv($integer * $factor[0], $denominator);
        if (1 > $canonical || $maximumCanonical < $canonical) {
            throw new InvalidArgumentException('Product physical fallback measurement is outside its permitted range.');
        }

        $normalized = false === strpos($value, '.')
            ? $value
            : rtrim(rtrim($value, '0'), '.');

        return '' === $normalized ? '0' : $normalized;
    }

    /**
     * @param array<mixed> $value
     * @param list<string> $keys
     */
    private static function requireExactKeys(array $value, array $keys): void
    {
        if (array_diff(array_keys($value), $keys) || array_diff($keys, array_keys($value))) {
            throw new InvalidArgumentException('The persisted delivery profile has an invalid shape.');
        }
    }
}
