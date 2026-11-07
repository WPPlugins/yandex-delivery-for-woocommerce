<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Order\Status;

use RuntimeException;

/** Uses WooCommerce CRUD objects, which are HPOS-safe. */
final class WordPressWooCommerceOrderStatusGateway implements WooCommerceOrderStatusGateway
{
    /** @var callable */
    private $orders;

    /** @param callable|null $orders Receives the Woo order ID and returns a WC_Order. */
    public function __construct(?callable $orders = null)
    {
        $this->orders = $orders ?: static function (string $orderId) {
            return function_exists('wc_get_order') ? wc_get_order($orderId) : null;
        };
    }

    public function getStatus(string $orderId): string
    {
        $order = $this->order($orderId);
        $status = $order->get_status();
        if (! is_string($status) || '' === $status) {
            throw new RuntimeException('WooCommerce order returned an invalid status.');
        }

        return $status;
    }

    public function updateStatus(string $orderId, string $status): void
    {
        $this->order($orderId)->update_status($status);
    }

    /** @return \WC_Order */
    private function order(string $orderId)
    {
        $order = call_user_func($this->orders, $orderId);
        if (
            ! is_object($order) || ! is_callable([ $order, 'get_status' ]) || ! is_callable([ $order, 'update_status' ])
        ) {
            throw new RuntimeException('WooCommerce order is unavailable.');
        }
        /** @var \WC_Order $order */

        return $order;
    }
}
