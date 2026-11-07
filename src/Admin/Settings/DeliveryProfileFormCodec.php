<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Settings;

use InvalidArgumentException;

/** Strict options.php form boundary for one complete global delivery profile. */
final class DeliveryProfileFormCodec
{
    /**
     * @param array<string, mixed> $form
     * @return array<string, mixed>
     */
    public static function normalize(array $form): array
    {
        self::exactKeys(
            $form,
            [ 'schema_version', 'shipping', 'product_physical_fallback', 'item_services' ],
            'Delivery profile form',
        );
        if ((string) $form['schema_version'] !== (string) DeliveryProfileCodec::SCHEMA_VERSION) {
            throw new InvalidArgumentException('Delivery profile form version is unsupported.');
        }
        if (! is_array($form['shipping'])) {
            throw new InvalidArgumentException('Delivery profile shipping form must be a map.');
        }
        self::exactKeys($form['shipping'], DeliveryProfileCodec::shippingKeys(), 'Delivery profile shipping form');
        $shipping = ShippingInstanceSettingsCodec::normalizeForm(
            [ SettingsSchema::INSTANCE_TITLE => 'Yandex Delivery' ] + $form['shipping'],
        );
        unset($shipping[ SettingsSchema::INSTANCE_TITLE ]);

        if (! is_array($form['product_physical_fallback'])) {
            throw new InvalidArgumentException('Product physical fallback form must be a map.');
        }
        $fallback = $form['product_physical_fallback'];
        self::exactKeys(
            $fallback,
            [ 'enabled', 'weight', 'length', 'width', 'height', 'weight_unit', 'dimension_unit' ],
            'Product physical fallback form',
        );
        foreach ([ 'weight', 'length', 'width', 'height', 'weight_unit', 'dimension_unit' ] as $key) {
            if (! is_string($fallback[ $key ])) {
                throw new InvalidArgumentException('Product physical fallback form value must be a string.');
            }
        }

        if (! is_array($form['item_services'])) {
            throw new InvalidArgumentException('Item services form must be a map.');
        }
        $services = $form['item_services'];
        self::exactKeys($services, [ 'fitting', 'particular_items_refuse' ], 'Item services form');

        return DeliveryProfileCodec::normalize([
            'schema_version' => DeliveryProfileCodec::SCHEMA_VERSION,
            'shipping' => $shipping,
            'product_physical_fallback' => [
                'enabled' => self::yesNo($fallback['enabled'], 'Product fallback'),
                'weight' => trim($fallback['weight']),
                'length' => trim($fallback['length']),
                'width' => trim($fallback['width']),
                'height' => trim($fallback['height']),
                'weight_unit' => trim($fallback['weight_unit']),
                'dimension_unit' => trim($fallback['dimension_unit']),
            ],
            'item_services' => [
                'fitting' => self::yesNo($services['fitting'], 'Fitting'),
                'particular_items_refuse' => self::yesNo(
                    $services['particular_items_refuse'],
                    'Partial refusal',
                ),
            ],
        ]);
    }

    /** @param mixed $value */
    private static function yesNo($value, string $label): bool
    {
        if ('yes' === $value) {
            return true;
        }
        if ('no' === $value) {
            return false;
        }

        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal allowlisted field label.
        throw new InvalidArgumentException($label . ' form value is invalid.');
    }

    /**
     * @param array<mixed> $value
     * @param list<string> $keys
     */
    private static function exactKeys(array $value, array $keys, string $label): void
    {
        if (array_diff(array_keys($value), $keys) || array_diff($keys, array_keys($value))) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal allowlisted section label.
            throw new InvalidArgumentException($label . ' has an invalid shape.');
        }
    }
}
