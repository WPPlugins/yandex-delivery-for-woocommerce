<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Settings;

use RuntimeException;

/** Automatic warehouse reconciliation requires explicit, site-local opt-in. */
final class WarehouseSyncSettings
{
    public const OPTION_NAME = 'ydwc_warehouse_auto_sync';

    public function enabled(): bool
    {
        return 'yes' === get_option(self::OPTION_NAME, 'no');
    }

    public function save(bool $enabled): void
    {
        update_option(self::OPTION_NAME, $enabled ? 'yes' : 'no', false);
        if ($enabled !== $this->enabled()) {
            throw new RuntimeException('Warehouse synchronization setting could not be saved.');
        }
    }
}
