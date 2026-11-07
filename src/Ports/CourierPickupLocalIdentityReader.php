<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Ports;

/** Resolves a site-scoped local numeric pickup ID without exposing operator identity to the browser. */
interface CourierPickupLocalIdentityReader
{
    public function operatorRequestIdForPickupId(int $pickupId): ?string;
}
