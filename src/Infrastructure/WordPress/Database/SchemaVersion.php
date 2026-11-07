<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database;

/**
 * Clean-install schema marker for the first public release.
 */
final class SchemaVersion
{
    public const OPTION_NAME = 'ydwc_schema_version';
    public const CURRENT     = 1;

    private function __construct()
    {
    }
}
