<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\CourierPickup\ReadModel;

interface CourierPickupDetailReader
{
    public function find(string $siteId, int $pickupId): ?CourierPickupDetail;

    /**
     * Resolve bounded server-side operation identities to local numeric IDs.
     *
     * @param string[] $operatorRequestIds
     * @return array<string,int>
     */
    public function localPickupIds(string $siteId, array $operatorRequestIds): array;
}
