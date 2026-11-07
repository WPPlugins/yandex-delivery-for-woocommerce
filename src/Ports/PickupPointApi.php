<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Ports;

use Yandex\Delivery\WooCommerce\Domain\Dto\PickupPoint\PickupPointPage;
use Yandex\Delivery\WooCommerce\Domain\Dto\PickupPoint\PickupPointSearchQuery;
use Yandex\Delivery\WooCommerce\Domain\Model\PickupPoint;

interface PickupPointApi
{
    public function search(PickupPointSearchQuery $query): PickupPointPage;

    /** Returns only the requested ID; a mismatched provider response is an error. */
    public function findById(string $pickupPointId): PickupPoint;
}
