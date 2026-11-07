<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Order\Package;

use InvalidArgumentException;
use RuntimeException;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\PackageIdentity;

/**
 * Finds the exact shipping item previously associated with a package.
 *
 * It deliberately reads order items through WooCommerce CRUD. This makes the
 * mapping work for both legacy post-backed orders and HPOS orders.
 */
final class OrderPackageShippingItemMapper
{
    /** @var ShippingItemPackageMetadataWriter */
    private $writer;

    public function __construct(ShippingItemPackageMetadataWriter $writer)
    {
        $this->writer = $writer;
    }

    /** @param object $shippingItem */
    public function associate(object $shippingItem, PackageIdentity $identity, string $fingerprint): void
    {
        $this->writer->write($shippingItem, $identity, $fingerprint);
    }

    /**
     * @param object $order A WC_Order-compatible order.
     * @return object|null A WC_Order_Item_Shipping-compatible item.
     */
    public function find(object $order, PackageIdentity $identity, string $fingerprint): ?object
    {
        if ('' === $fingerprint) {
            throw new InvalidArgumentException('Package fingerprint is required.');
        }
        if (! method_exists($order, 'get_items')) {
            throw new InvalidArgumentException('Order must support WooCommerce CRUD item reads.');
        }

        $matches = [];
        foreach ($order->get_items('shipping') as $shippingItem) {
            if (! is_object($shippingItem) || ! method_exists($shippingItem, 'get_meta')) {
                continue;
            }
            /** @var \WC_Order_Item_Shipping $shippingItem */
            if ($this->matches($shippingItem, $identity, $fingerprint)) {
                $matches[] = $shippingItem;
            }
        }

        if (1 < count($matches)) {
            throw new RuntimeException('More than one shipping item matches the package identity.');
        }

        return $matches[0] ?? null;
    }

    /** @param \WC_Order_Item_Shipping $shippingItem */
    private function matches(object $shippingItem, PackageIdentity $identity, string $fingerprint): bool
    {
        $scope = $identity->getScope();

        return $scope->getPackageKey() === (string) $shippingItem->get_meta(
            ShippingItemPackageMetadataWriter::PACKAGE_KEY_META_KEY,
            true,
        )
            && $scope->getShippingMethodInstanceId() === (string) $shippingItem->get_meta(
                ShippingItemPackageMetadataWriter::SHIPPING_METHOD_INSTANCE_ID_META_KEY,
                true,
            )
            && $identity->getSelectedRateId() === (string) $shippingItem->get_meta(
                ShippingItemPackageMetadataWriter::SELECTED_RATE_ID_META_KEY,
                true,
            )
            && $fingerprint === (string) $shippingItem->get_meta(
                ShippingItemPackageMetadataWriter::FINGERPRINT_META_KEY,
                true,
            );
    }
}
