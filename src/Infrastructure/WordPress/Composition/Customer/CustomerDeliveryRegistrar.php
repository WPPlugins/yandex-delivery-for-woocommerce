<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Composition\Customer;

use Yandex\Delivery\WooCommerce\Customer\Delivery\{
    CustomerDeliveryRenderer,
    CustomerDeliveryViewReader,
    CustomerOrderAccessPolicy,
};

/** Public WooCommerce hook owner; no mutation or provider API exists at this boundary. */
final class CustomerDeliveryRegistrar
{
    /** @var CustomerDeliveryViewReader */ private $views;
    /** @var CustomerDeliveryRenderer */ private $renderer;
    /** @var CustomerOrderAccessPolicy */ private $access;

    public function __construct(
        CustomerDeliveryViewReader $views,
        CustomerDeliveryRenderer $renderer,
        CustomerOrderAccessPolicy $access
    ) {
        $this->views = $views;
        $this->renderer = $renderer;
        $this->access = $access;
    }

    public function register(): void
    {
        add_action('woocommerce_order_details_after_order_table', [ $this, 'orderDetails' ], 20, 1);
        add_action('woocommerce_email_after_order_table', [ $this, 'email' ], 20, 4);
    }

    /** @param mixed $order */
    public function orderDetails($order): void
    {
        if (! is_object($order) || ! $this->access->canView($order)) {
            return;
        }
        $view = $this->views->read($order);
        if (null !== $view) {
            $this->renderer->renderHtml($view);
        }
    }

    /**
     * @param mixed $order
     * @param mixed $sentToAdmin
     * @param mixed $plainText
     * @param mixed $email
     */
    public function email($order, $sentToAdmin, $plainText, $email = null): void
    {
        unset($email);
        if (true === $sentToAdmin || ! is_object($order)) {
            return;
        }
        $view = $this->views->read($order);
        if (null === $view) {
            return;
        }
        if (true === $plainText) {
            echo esc_html($this->renderer->plain($view));
            return;
        }
        $this->renderer->renderHtml($view);
    }
}
