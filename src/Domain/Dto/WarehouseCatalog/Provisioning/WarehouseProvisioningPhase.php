<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Dto\WarehouseCatalog\Provisioning;

final class WarehouseProvisioningPhase
{
    public const PREPARED = 'PREPARED';
    public const EXECUTING = 'EXECUTING';
    public const UNKNOWN = 'UNKNOWN';
    public const RECONCILING = 'RECONCILING';
    public const RETRY_READY = 'RETRY_READY';

    private function __construct()
    {
    }

    public static function consumesCapacity(string $phase): bool
    {
        return in_array(
            $phase,
            [ self::PREPARED, self::EXECUTING, self::UNKNOWN, self::RECONCILING, self::RETRY_READY ],
            true,
        );
    }
}
