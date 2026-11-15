<?php

declare(strict_types=1);

/** @var \WC_Order $order */
/** @var \WC_Email $email */
/** @var string $email_heading */
/** @var string $additional_content */
/** @var string $tracking_number */
/** @var string|null $tracking_url */

defined('ABSPATH') || exit;

do_action('woocommerce_email_header', $email_heading, $email);
?>
<p><?php echo esc_html__('Hello,', 'yandex-delivery-for-woocommerce'); ?></p>
<p><?php echo esc_html__('Delivery information for your order:', 'yandex-delivery-for-woocommerce'); ?></p>
<blockquote>
<p><?php echo esc_html__('Yandex Delivery', 'yandex-delivery-for-woocommerce'); ?><br>
    <?php echo esc_html__('Tracking number:', 'yandex-delivery-for-woocommerce'); ?>
    <strong><?php echo esc_html($tracking_number); ?></strong></p>
<?php if (null !== $tracking_url) : ?>
<p><a href="<?php echo esc_url($tracking_url); ?>">
    <?php echo esc_html__('Track shipment', 'yandex-delivery-for-woocommerce'); ?></a></p>
<?php endif; ?>
</blockquote>
<p><?php echo esc_html__('Order details:', 'yandex-delivery-for-woocommerce'); ?></p>
<?php do_action('woocommerce_email_order_details', $order, false, false, $email); ?>
<?php if ('' !== $additional_content) : ?>
    <?php echo wp_kses_post(wpautop(wptexturize($additional_content))); ?>
<?php endif; ?>
<?php do_action('woocommerce_email_footer', $email); ?>
