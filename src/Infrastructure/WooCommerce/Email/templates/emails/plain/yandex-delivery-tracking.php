<?php

declare(strict_types=1);

// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Plain-text email; strip tags, do not HTML-encode text or URL query separators.
/** @var \WC_Order $order */
/** @var string $email_heading */
/** @var string $additional_content */
/** @var string $tracking_number */
/** @var string|null $tracking_url */
/** @var \WC_Email $email */

defined('ABSPATH') || exit;

echo wp_strip_all_tags($email_heading) . "\n\n";
echo wp_strip_all_tags(__('Hello,', 'yandex-delivery-for-woocommerce')) . "\n\n";
echo wp_strip_all_tags(__('Delivery information for your order:', 'yandex-delivery-for-woocommerce')) . "\n\n";
echo wp_strip_all_tags(__('Yandex Delivery', 'yandex-delivery-for-woocommerce')) . "\n";
echo wp_strip_all_tags(__('Tracking number:', 'yandex-delivery-for-woocommerce')) . ' ' . $tracking_number . "\n";
if (null !== $tracking_url) {
    echo wp_strip_all_tags(__('Track shipment', 'yandex-delivery-for-woocommerce')) . ': '
        . esc_url_raw($tracking_url) . "\n";
}
echo "\n" . wp_strip_all_tags(__('Order details:', 'yandex-delivery-for-woocommerce')) . "\n\n";
do_action('woocommerce_email_order_details', $order, false, true, $email);
echo "\n" . wp_strip_all_tags($additional_content) . "\n\n";
echo wp_strip_all_tags(apply_filters('woocommerce_email_footer_text', get_option('woocommerce_email_footer_text')));
