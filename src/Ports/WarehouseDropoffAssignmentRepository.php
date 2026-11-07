<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Ports;

use Yandex\Delivery\WooCommerce\Domain\Model\Warehouse;

/** Atomic compare-and-set seam for one warehouse handoff assignment. */
interface WarehouseDropoffAssignmentRepository extends WarehouseRepository
{
    public function compareAndSetDropoff(
        string $stationId,
        ?string $expectedPointId,
        ?string $replacementPointId
    ): Warehouse;
}
