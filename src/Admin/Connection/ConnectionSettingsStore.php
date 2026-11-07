<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Connection;

/**
 * Persistence boundary for the complete, validated connection form.
 */
interface ConnectionSettingsStore
{
    public function save(ConnectionSettings $settings): void;
}
