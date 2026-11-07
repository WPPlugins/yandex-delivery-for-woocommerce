<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Ports;

use Yandex\Delivery\WooCommerce\Application\CourierPickup\Selection\PickupCandidateRecord;

/** Site-scoped raw shipment rows used only by the P65 pickup selector. */
interface P65CourierPickupCandidateReader
{
    /** @return PickupCandidateRecord[] ordered by shipment id */
    public function listForSite(string $siteId, int $limit): array;

    public function findForSite(string $siteId, string $shipmentKey): ?PickupCandidateRecord;
}
