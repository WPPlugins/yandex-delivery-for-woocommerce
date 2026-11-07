<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Order\Package;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\PackageIdentity;

/**
 * The single CRUD write path for package metadata on Woo shipping items.
 */
final class ShippingItemPackageMetadataWriter
{
    public const PACKAGE_KEY_META_KEY                 = InternalShippingItemMeta::PACKAGE_KEY;
    public const SHIPPING_METHOD_INSTANCE_ID_META_KEY = InternalShippingItemMeta::SHIPPING_METHOD_INSTANCE_ID;
    public const SELECTED_RATE_ID_META_KEY            = InternalShippingItemMeta::SELECTED_RATE_ID;
    public const FINGERPRINT_META_KEY                 = InternalShippingItemMeta::PACKAGE_FINGERPRINT;

    /**
     * @param object $shippingItem A WC_Order_Item_Shipping-compatible item.
     */
    public function write(object $shippingItem, PackageIdentity $identity, string $fingerprint): void
    {
        if ('' === $fingerprint) {
            throw new InvalidArgumentException('Package fingerprint is required.');
        }
        if (! method_exists($shippingItem, 'update_meta_data') || ! method_exists($shippingItem, 'save')) {
            throw new InvalidArgumentException('Shipping item must support WooCommerce CRUD metadata writes.');
        }

        $scope = $identity->getScope();
        $shippingItem->update_meta_data(self::PACKAGE_KEY_META_KEY, $scope->getPackageKey());
        $shippingItem->update_meta_data(
            self::SHIPPING_METHOD_INSTANCE_ID_META_KEY,
            $scope->getShippingMethodInstanceId(),
        );
        $shippingItem->update_meta_data(self::SELECTED_RATE_ID_META_KEY, $identity->getSelectedRateId());
        $shippingItem->update_meta_data(self::FINGERPRINT_META_KEY, $fingerprint);
        $shippingItem->save();
    }
}
