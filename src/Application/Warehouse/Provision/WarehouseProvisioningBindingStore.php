<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Warehouse\Provision;

/**
 * Durable non-secret recovery metadata.  This port deliberately has no
 * capacity, reservation-phase, or configured-warehouse responsibilities.
 */
interface WarehouseProvisioningBindingStore
{
    public function read(): ?WarehouseProvisioningBinding;

    public function write(WarehouseProvisioningBinding $binding): void;

    public function clear(): void;
}
