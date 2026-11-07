<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress;

/**
 * Renders compatibility failures in the WordPress administration area.
 */
final class AdminNotice
{
    /**
     * @var string
     */
    private static $message = '';

    public static function register(string $message): void
    {
        self::$message = $message;
        add_action('admin_notices', [ self::class, 'render' ]);
    }

    public static function render(): void
    {
        if ('' === self::$message) {
            return;
        }

        echo '<div class="notice notice-error"><p>';
        echo esc_html(self::$message);
        echo '</p></div>';
    }
}
