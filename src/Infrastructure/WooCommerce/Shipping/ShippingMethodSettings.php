<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Shipping;

/**
 * The shared instance schema for every Yandex Delivery shipping-method instance.
 */
final class ShippingMethodSettings
{
    private function __construct()
    {
    }

    /** @return array<string, array<string, mixed>> */
    public static function instanceFormFields(): array
    {
        return [
            'delivery_profile_editor' => [
                'title' => __('Delivery profile', 'yandex-delivery-for-woocommerce'),
                'type' => 'ydwc_delivery_profile',
                'description' => __(
                    'Inherit the global delivery profile or replace it completely for this zone.',
                    'yandex-delivery-for-woocommerce',
                ),
                'default' => '',
                'desc_tip' => false,
            ],
        ];
    }
}
