<?php

/**
 * Plugin Name:       Yandex Delivery for WooCommerce
 * Plugin URI:        https://yandex.ru/support/delivery-profile/
 * Description:       Yandex Delivery integration for WooCommerce.
 * Author:            Yandex Logistics
 * Version:           1.0.17
 * Requires at least: 6.2
 * Requires Plugins:  woocommerce
 * Requires PHP:      7.4
 * WC requires at least: 7.3.0
 * WC tested up to:    11.2.2
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       yandex-delivery-for-woocommerce
 * Domain Path:       /languages
 *
 * @package YandexDeliveryWooCommerce
 */

/*
 * Copyright (C) 2026 Yandex Logistics.
 *
 * This program is free software: you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by the
 * Free Software Foundation, either version 2 of the License, or (at your
 * option) any later version.
 *
 * This program is distributed in the hope that it will be useful, but
 * WITHOUT ANY WARRANTY; without even the implied warranty of MERCHANTABILITY
 * or FITNESS FOR A PARTICULAR PURPOSE. See the GNU General Public License
 * for more details. You should have received a copy with this program;
 * if not, see https://www.gnu.org/licenses/.
 */

defined('ABSPATH') || exit;

const YDWC_MINIMUM_PHP_VERSION = '7.4';
const YDWC_PLUGIN_FILE         = __FILE__;
const YDWC_VERSION             = '1.0.17';

/**
 * Shows a dependency error without loading the Composer autoloader.
 *
 * @return void
 */
function ydwc_render_bootstrap_error()
{
    $message = isset($GLOBALS['ydwc_bootstrap_error'])
        ? (string) $GLOBALS['ydwc_bootstrap_error']
        : __('Yandex Delivery for WooCommerce could not be started.', 'yandex-delivery-for-woocommerce');

    echo '<div class="notice notice-error"><p>';
    echo esc_html($message);
    echo '</p></div>';
}

/**
 * Defers a bootstrap error until WordPress can render admin notices.
 *
 * @param string $message Error safe for display to an administrator.
 *
 * @return void
 */
function ydwc_register_bootstrap_error($message)
{
    $GLOBALS['ydwc_bootstrap_error'] = $message;
    add_action('admin_notices', 'ydwc_render_bootstrap_error');
}

if (version_compare(PHP_VERSION, YDWC_MINIMUM_PHP_VERSION, '<')) {
    ydwc_register_bootstrap_error(
        sprintf(
            /* translators: 1: minimum PHP version, 2: current PHP version. */
            __(
                'Yandex Delivery for WooCommerce requires PHP %1$s or newer. The current version is %2$s.',
                'yandex-delivery-for-woocommerce',
            ),
            YDWC_MINIMUM_PHP_VERSION,
            PHP_VERSION,
        ),
    );

    return;
}

$ydwc_autoloader = __DIR__ . '/vendor/autoload.php';

if (! is_readable($ydwc_autoloader)) {
    ydwc_register_bootstrap_error(
        __(
            'Yandex Delivery for WooCommerce is incomplete. Reinstall it from a release package.',
            'yandex-delivery-for-woocommerce',
        ),
    );

    return;
}

require_once $ydwc_autoloader;

\Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Plugin::register(YDWC_PLUGIN_FILE);
