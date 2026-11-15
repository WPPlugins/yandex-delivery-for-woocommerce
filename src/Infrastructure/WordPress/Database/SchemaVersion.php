<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database;

/**
 * Durable storage schema version.
 */
final class SchemaVersion
{
    public const OPTION_NAME = 'ydwc_schema_version';
    public const CURRENT     = 2;

    private function __construct()
    {
    }
}
