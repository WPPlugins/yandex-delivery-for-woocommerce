<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Ports;

use Yandex\Delivery\WooCommerce\Domain\Model\CourierPickup;

/** Site-scoped, provider-free read boundary for plugin-created pickup history. */
interface CourierPickupHistoryRepository extends CourierPickupRepository
{
    /** @return CourierPickup[] */
    public function listRecent(int $limit, int $offset, ?string $stationId = null): array;

    public function countRecent(?string $stationId = null): int;
}
