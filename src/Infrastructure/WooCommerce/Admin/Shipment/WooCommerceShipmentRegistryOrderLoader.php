<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Admin\Shipment;

use InvalidArgumentException;
use RuntimeException;
use Yandex\Delivery\WooCommerce\Admin\Shipment\Registry\{
    ShipmentRegistryOrderLoader,
    ShipmentRegistryOrderSummary,
};

/** Loads one bounded registry page through the HPOS-neutral WooCommerce CRUD API. */
final class WooCommerceShipmentRegistryOrderLoader implements ShipmentRegistryOrderLoader
{
    private const MAX_ORDERS = 50;

    /** @var callable(array<string,mixed>): mixed */
    private $loadOrders;

    /** @param callable(array<string,mixed>): mixed|null $loadOrders */
    public function __construct(?callable $loadOrders = null)
    {
        $this->loadOrders = $loadOrders ?? static function (array $arguments) {
            return wc_get_orders($arguments);
        };
    }

    public function load(array $orderIds): array
    {
        $unique = [];
        foreach ($orderIds as $orderId) {
            if (! is_int($orderId) || 1 > $orderId) {
                throw new InvalidArgumentException('Shipment registry order IDs are invalid.');
            }
            $unique[ $orderId ] = $orderId;
        }
        $orderIds = array_values($unique);
        if (self::MAX_ORDERS < count($orderIds)) {
            throw new InvalidArgumentException('Shipment registry order batch exceeds its hard limit.');
        }
        if ([] === $orderIds) {
            return [];
        }

        $orders = call_user_func(
            $this->loadOrders,
            [
                'include' => $orderIds,
                'limit' => count($orderIds),
                'return' => 'objects',
            ],
        );
        if (! is_array($orders)) {
            throw new RuntimeException('WooCommerce shipment registry orders could not be loaded.');
        }

        $summaries = [];
        foreach ($orders as $order) {
            $summary = $this->summary($order, $orderIds);
            if (null !== $summary) {
                $summaries[ $summary->orderId() ] = $summary;
            }
        }

        return $summaries;
    }

    /**
     * @param mixed $order
     * @param int[] $expectedIds
     */
    private function summary($order, array $expectedIds): ?ShipmentRegistryOrderSummary
    {
        if (
            ! is_object($order)
            || ! method_exists($order, 'get_id')
            || ! method_exists($order, 'get_order_number')
            || ! method_exists($order, 'get_status')
        ) {
            return null;
        }
        $orderId = $order->get_id();
        $number = $order->get_order_number();
        $status = $order->get_status();
        if (
            ! is_int($orderId)
            || ! in_array($orderId, $expectedIds, true)
            || (! is_string($number) && ! is_int($number))
            || ! is_string($status)
        ) {
            return null;
        }
        $status = strtolower((string) preg_replace('/^wc-/', '', $status));
        $editUrl = method_exists($order, 'get_edit_order_url') ? $order->get_edit_order_url() : null;
        if (null !== $editUrl && ! is_string($editUrl)) {
            $editUrl = null;
        }
        try {
            return new ShipmentRegistryOrderSummary($orderId, true, (string) $number, $status, $editUrl);
        } catch (InvalidArgumentException $exception) {
            return null;
        }
    }
}
