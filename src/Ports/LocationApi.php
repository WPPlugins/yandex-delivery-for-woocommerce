<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Ports;

use Yandex\Delivery\WooCommerce\Domain\Dto\PickupPoint\LocationVariant;

interface LocationApi
{
    /** @return LocationVariant[] */
    public function detectLocations(string $location): array;
}
