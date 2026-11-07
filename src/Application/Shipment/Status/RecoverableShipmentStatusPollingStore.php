<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Shipment\Status;

use DateTimeImmutable;

/** Production extension used by the restart-safe recurring polling sweep. */
interface RecoverableShipmentStatusPollingStore extends ShipmentStatusPollingStore
{
    /** @return string[] Due, non-terminal shipment keys for one site. */
    public function recoverableShipmentKeys(string $siteId, DateTimeImmutable $now, int $limit): array;
}
