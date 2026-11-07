<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Shipment\Handoff;

use Throwable;
use Yandex\Delivery\WooCommerce\Ports\ErrorLogger;

/** Reconciles only explicit classic/HPOS admin saves, before status-triggered jobs. */
final class OrderPaymentSaveHandler
{
    /** @var callable(\WC_Order):bool */
    private $synchronize;
    /** @var ErrorLogger|null */
    private $logger;
    /** @var array<int,bool> */
    private $pending = [];

    /** @param callable(\WC_Order):bool $synchronize */
    public function __construct(callable $synchronize, ?ErrorLogger $logger = null)
    {
        $this->synchronize = $synchronize;
        $this->logger = $logger;
    }

    public function register(): void
    {
        // Both order editors save order data at priority 40, after item edits.
        add_action('woocommerce_process_shop_order_meta', [$this, 'captureAdminSave'], 39, 1);
        add_action('woocommerce_process_shop_order_meta', [$this, 'finishAdminSave'], 41, 1);
        add_action('woocommerce_after_order_object_save', [$this, 'afterOrderSave'], 10, 1);
    }

    public function captureAdminSave(int $orderId): void
    {
        // WooCommerce validates the save nonce before its admin-process hook.
        if (current_user_can('manage_woocommerce') && current_user_can('edit_shop_order', $orderId)) {
            $this->pending[$orderId] = true;
        }
    }

    public function finishAdminSave(int $orderId): void
    {
        unset($this->pending[$orderId]);
    }

    public function afterOrderSave(\WC_Order $order): void
    {
        $id = (int) $order->get_id();
        if (! isset($this->pending[$id])) {
            return;
        }
        unset($this->pending[$id]);
        try {
            ($this->synchronize)($order);
        } catch (Throwable $exception) {
            if (class_exists('WC_Admin_Meta_Boxes')) {
                \WC_Admin_Meta_Boxes::add_error($this->message($exception));
            }
            if (null !== $this->logger) {
                try {
                    $this->logger->error('admin.order_payment_sync_failed', [
                        'order_id' => $id,
                        'reason' => $exception instanceof ShipmentInputException
                            ? $exception->getErrorCode() : 'persistence_conflict',
                    ]);
                } catch (Throwable $loggingFailure) {
                    // Logging must not interrupt WooCommerce's order save.
                }
            }
        }
    }

    private function message(Throwable $exception): string
    {
        $code = $exception instanceof ShipmentInputException ? $exception->getErrorCode() : '';
        if ('shipment_already_started' === $code) {
            return __(
                'Yandex Delivery: shipment creation has already started. Its payment terms were not changed.',
                'yandex-delivery-for-woocommerce',
            );
        }
        if ('claim_conflict' === $code) {
            return __(
                'Yandex Delivery: the shipment is being processed. Save the order again after processing finishes to synchronize payment terms.',
                'yandex-delivery-for-woocommerce',
            );
        }
        if ('pickup_payment_unsupported' === $code) {
            return __(
                'Yandex Delivery: the selected pickup point does not support payment on receipt. Delivery payment terms were not changed.',
                'yandex-delivery-for-woocommerce',
            );
        }

        return __(
            'Yandex Delivery: payment terms could not be synchronized. Check the order items and delivery address. The previously saved delivery terms were kept.',
            'yandex-delivery-for-woocommerce',
        );
    }
}
