<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Settings;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Application\Shipment\Runtime\ShipmentRuntimeConfiguration;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Settings\ShipmentRuntime\ShipmentRuntimeSettingsCodec;

/** Validates the delivery choices submitted from Quick Setup. */
final class QuickSetupFormCodec
{
    /**
     * @param array<string,mixed> $settings
     * @param array<string,mixed> $form
     * @return array<string,mixed>
     */
    public static function mergeSettings(array $settings, array $form): array
    {
        if (array_key_exists('shipment_creation_mode', $form)) {
            $mode = $form['shipment_creation_mode'];
            unset($form['shipment_creation_mode']);
            if (! in_array($mode, [ 'automatic', ShipmentRuntimeConfiguration::MANUAL_CREATE ], true)) {
                throw new InvalidArgumentException('Invalid shipment creation mode.');
            }

            $runtime = (new ShipmentRuntimeSettingsCodec())->fromSettings($settings);
            $trigger = 'automatic' === $mode ? self::automaticTrigger($runtime) : $mode;
            if ($trigger !== $runtime->createTrigger()) {
                $settings['shipment_runtime']['schema_version'] = ShipmentRuntimeSettingsCodec::SCHEMA_VERSION;
                $settings['shipment_runtime']['create_trigger'] = $trigger;
            }
        }
        $settings['delivery_profile'] = self::merge($settings['delivery_profile'], $form);

        return $settings;
    }

    public static function automaticTrigger(ShipmentRuntimeConfiguration $runtime): string
    {
        if (ShipmentRuntimeConfiguration::MANUAL_CREATE !== $runtime->createTrigger()) {
            return $runtime->createTrigger();
        }

        // A terminal status cannot also trigger a new shipment.
        $choices = array_diff(ShipmentRuntimeSettingsCodec::createTriggers(), [
            ShipmentRuntimeConfiguration::MANUAL_CREATE,
            $runtime->deliveredStatus(),
            $runtime->returnedStatus(),
            $runtime->cancelledStatus(),
        ]);

        return array_values($choices)[0];
    }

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
