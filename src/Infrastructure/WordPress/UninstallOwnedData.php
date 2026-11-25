<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress;

use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\SchemaVersion;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Settings\DeliveryProfile\WordPressDeliveryProfileMigration;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Settings\WarehouseSyncSettings;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Settings\HandoffSettings;

/** Exact durable and cache records owned by the plugin's uninstall lifecycle. */
final class UninstallOwnedData
{
    public const ACTION_SCHEDULER_GROUP = 'yandex-delivery-woocommerce';
    public const DELETE_DATA_OPTION     = 'ydwc_delete_data_on_uninstall';

    /** @return string[] */
    public static function staticOptionNames(): array
    {
        return [
            'yandex_delivery_settings',
            'yandex_delivery_secrets',
            ActivationNotice::OPTION_NAME,
            'yandex_delivery_onboarding_state',
            'yandex_delivery_warehouse_provisioning',
            WarehouseSyncSettings::OPTION_NAME,
            HandoffSettings::OPTION,
            HandoffSettings::MIGRATED_POINT,
            WordPressDeliveryProfileMigration::STATE_OPTION,
            SchemaVersion::OPTION_NAME,
            self::DELETE_DATA_OPTION,
        ];
    }

    /**
     * Each pattern contains one deliberate SQL LIKE wildcard. Every other
     * character is escaped before the pattern reaches the database.
     *
     * @return string[]
     */
    public static function dynamicOptionPatterns(): array
    {
        return [
            'woocommerce_yandex_delivery_%_settings',
            '_ydwc_operator_request_%',
            'ydwc_as_owned_v2_%',
            'ydwc_as_lifecycle_v2_%',
            'yandex_delivery_lock_v1_%',
        ];
    }

    /** @return string[] */
    public static function transientOptionPatterns(): array
    {
        return [
            '_transient_ydwc_raw_quote_%',
            '_transient_timeout_ydwc_raw_quote_%',
        ];
    }
}
