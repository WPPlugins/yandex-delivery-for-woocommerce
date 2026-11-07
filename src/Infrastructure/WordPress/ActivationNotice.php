<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress;

/** One-time, site-scoped activation guidance without a forced redirect. */
final class ActivationNotice
{
    public const OPTION_NAME = 'yandex_delivery_activation_notice';
    private const PENDING = 'pending';

    public static function markForDisplay(): void
    {
        update_option(self::OPTION_NAME, self::PENDING, false);
    }

    public static function register(): void
    {
        if (self::PENDING !== get_option(self::OPTION_NAME, '')) {
            return;
        }

        add_action('admin_notices', [ self::class, 'render' ]);
    }

    public static function render(): void
    {
        // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce registers this core administration capability.
        if (self::PENDING !== get_option(self::OPTION_NAME, '') || ! current_user_can('manage_woocommerce')) {
            return;
        }

        delete_option(self::OPTION_NAME);
        $settingsUrl = admin_url('admin.php?page=yandex-delivery');

        echo '<div class="notice notice-success is-dismissible"><p>';
        echo esc_html(
            __(
                'Yandex Delivery is activated. Complete the required settings before using it at checkout.',
                'yandex-delivery-for-woocommerce',
            ),
        );
        echo '</p><p><a class="button button-primary" href="' . esc_url($settingsUrl) . '">';
        echo esc_html(__('Open Yandex Delivery settings', 'yandex-delivery-for-woocommerce'));
        echo '</a></p></div>';
    }
}
