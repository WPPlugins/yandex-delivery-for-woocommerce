<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Shipment\Cancel;

use DateTimeImmutable;
use Yandex\Delivery\WooCommerce\Application\Shipment\Status\ShipmentStatusPollingAttempt;

/** The claim must be won before the provider boundary is crossed. */
interface ShipmentCancellationClaimStore extends ShipmentCancellationStore
{
    public function claim(string $shipmentKey, DateTimeImmutable $now): ?ShipmentCancellationRecord;

    public function accept(ShipmentCancellationRecord $claim): ?ShipmentCancellationRecord;

    /** Persists a provider-declared rejection; it is neither retryable nor uncertain. */
    public function reject(ShipmentCancellationRecord $claim, string $evidenceCode): ?ShipmentCancellationRecord;

    public function markUnknown(ShipmentCancellationRecord $claim, string $evidenceCode): ?ShipmentCancellationRecord;

    /** Confirms observed cancellation without requiring the subsequent return to be complete. */
    public function confirmObservedCancelled(ShipmentStatusPollingAttempt $attempt): ?ShipmentCancellationRecord;
}
