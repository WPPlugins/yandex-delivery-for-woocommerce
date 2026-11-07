<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Dto\WarehouseCatalog\Provisioning;

/** Outcomes intentionally distinguish a durable uncertainty from a retry. */
final class WarehouseProvisioningOutcome
{
    public const ACQUIRED = 'ACQUIRED';
    public const ALREADY_CONFIGURED = 'ALREADY_CONFIGURED';
    public const ACTIVE = 'ACTIVE';
    public const NEEDS_RECONCILIATION = 'NEEDS_RECONCILIATION';
    public const RETRY_READY = 'RETRY_READY';
    public const CONFLICT = 'CONFLICT';
    public const CAPACITY_REJECTED = 'CAPACITY_REJECTED';

    private function __construct()
    {
    }
}
