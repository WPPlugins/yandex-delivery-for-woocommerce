<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\CourierPickup\ReadModel;

interface ActiveCourierPickupReader
{
    /** @return CourierPickupDetail[] one non-terminal pickup per warehouse */
    public function listActive(string $siteId): array;
}
