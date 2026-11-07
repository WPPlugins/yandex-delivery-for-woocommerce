<?php

/**
 * Always cancel plugin schedules; remove stored data only after exact opt-in.
 *
 * @package YandexDeliveryWooCommerce
 */

defined('WP_UNINSTALL_PLUGIN') || exit;

$ydwc_autoloader = __DIR__ . '/vendor/autoload.php';
if (! is_readable($ydwc_autoloader)) {
    return;
}

require_once $ydwc_autoloader;

global $wpdb;
/** @var \wpdb $wpdb */

\Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Uninstaller::forWordPress($wpdb)->run();
