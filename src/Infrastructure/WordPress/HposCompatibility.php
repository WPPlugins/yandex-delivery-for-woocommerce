<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress;

use Automattic\WooCommerce\Utilities\FeaturesUtil;

/**
 * Declares that order data is accessed only through WooCommerce CRUD APIs.
 */
final class HposCompatibility
{
    public static function declare(string $pluginFile): void
    {
        if (! class_exists(FeaturesUtil::class)) {
            return;
        }

        FeaturesUtil::declare_compatibility('custom_order_tables', $pluginFile, true);
    }
}
