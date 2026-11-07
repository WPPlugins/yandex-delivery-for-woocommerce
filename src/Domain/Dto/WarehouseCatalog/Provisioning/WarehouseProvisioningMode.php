<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Dto\WarehouseCatalog\Provisioning;

final class WarehouseProvisioningMode
{
    public const CREATE = 'CREATE';
    public const IMPORT = 'IMPORT';

    private function __construct()
    {
    }
}
