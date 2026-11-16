<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Settings;

use InvalidArgumentException;

/** Strict options.php boundary for the small delivery profile subset owned by Quick Setup. */
final class QuickSetupFormCodec
{
    /**
     * @param array<string,mixed> $currentProfile
     * @param array<string,mixed> $form
     * @return array<string,mixed>
     */
    public static function merge(array $currentProfile, array $form): array
    {
        self::exactKeys(
            $form,
            [
                'courier_enabled',
                'pickup_enabled',
                'map_enabled',
                'product_physical_fallback_enabled',
                'combine_order_items',
            ],
        );

        $profile = DeliveryProfileCodec::normalize($currentProfile);
        $profile['shipping'][ SettingsSchema::INSTANCE_COURIER_ENABLED ] = self::yesNo(
            $form['courier_enabled'],
            'Courier delivery',
        ) ? 'yes' : 'no';
        $profile['shipping'][ SettingsSchema::INSTANCE_PICKUP_ENABLED ] = self::yesNo(
            $form['pickup_enabled'],
            'Pickup delivery',
        ) ? 'yes' : 'no';
        $profile['shipping'][ SettingsSchema::INSTANCE_MAP_ENABLED ] = self::yesNo(
            $form['map_enabled'],
            'Pickup presentation',
        ) ? 'yes' : 'no';
        $profile['product_physical_fallback']['enabled'] = self::yesNo(
            $form['product_physical_fallback_enabled'],
            'Product physical fallback',
        );
        $profile['shipping'][ SettingsSchema::INSTANCE_COMBINE_ORDER_ITEMS ] = self::yesNo(
            $form['combine_order_items'],
            'Combine order items',
        ) ? 'yes' : 'no';

        return DeliveryProfileCodec::normalize($profile);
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
    private static function exactKeys(array $value, array $keys): void
    {
        if (array_diff(array_keys($value), $keys) || array_diff($keys, array_keys($value))) {
            throw new InvalidArgumentException('Quick Setup form has an invalid shape.');
        }
    }
}
