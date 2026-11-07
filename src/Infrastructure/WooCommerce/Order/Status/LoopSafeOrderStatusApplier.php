<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Order\Status;

use Yandex\Delivery\WooCommerce\Application\Shipment\Status\OrderStatusApplier;
use Yandex\Delivery\WooCommerce\Application\Shipment\Runtime\ShipmentRuntimeConfiguration;
use Yandex\Delivery\WooCommerce\Domain\Policy\StatusDecision;

/**
 * Makes a policy decision observable in WooCommerce at most once. Comparing
 * the already-current status prevents a Woo status hook from re-enqueuing the
 * same terminal polling action indefinitely.
 */
final class LoopSafeOrderStatusApplier implements OrderStatusApplier
{
    /** @var WooCommerceOrderStatusGateway */
    private $orders;

    /** @var string */
    private $delivered;

    /** @var string */
    private $cancelled;

    /** @var string */
    private $returned;

    public function __construct(WooCommerceOrderStatusGateway $orders, ShipmentRuntimeConfiguration $configuration)
    {
        $this->orders    = $orders;
        $this->delivered = self::normalize($configuration->deliveredStatus());
        $this->returned  = self::normalize($configuration->returnedStatus());
        $this->cancelled = self::normalize($configuration->cancelledStatus());
    }

    public function apply(string $orderId, $decision): bool
    {
        $status = $this->status($decision);
        if (null === $status) {
            return false;
        }

        if (self::normalize($status) === self::normalize($this->orders->getStatus($orderId))) {
            return false;
        }

        $this->orders->updateStatus($orderId, $status);

        return true;
    }

    /** @param mixed $decision */
    private function status($decision): ?string
    {
        if (! $decision instanceof StatusDecision || StatusDecision::SET_ORDER_STATUS !== $decision->getAction()) {
            return null;
        }

        $target = $decision->getTargetStatus();
        if (null === $target) {
            return null;
        }

        $target = self::normalize($target);
        if ('' === $target || 'no_change' === $target) {
            return null;
        }

        return $target === $this->delivered
            || ('no_change' !== $this->returned && $target === $this->returned)
            || ('no_change' !== $this->cancelled && $target === $this->cancelled)
            ? $target
            : null;
    }

    private static function normalize(string $status): string
    {
        return strtolower(preg_replace('/^wc-/', '', trim($status)) ?: '');
    }
}
