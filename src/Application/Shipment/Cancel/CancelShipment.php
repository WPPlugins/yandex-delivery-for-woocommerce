<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Shipment\Cancel;

use DateTimeImmutable;
use Throwable;
use Yandex\Delivery\WooCommerce\Application\Shipment\Status\ShipmentStatusPollingAttempt;
use Yandex\Delivery\WooCommerce\Ports\ErrorLogger;

/**
 * Sends one cancellation request at most. An indeterminate provider response
 * is persisted as a manual-action state so it cannot be retried blindly.
 */
final class CancelShipment
{
    /** @var ShipmentCancellationGateway */
    private $gateway;

    /** @var ShipmentCancellationClaimStore */
    private $store;

    /** @var ErrorLogger|null */
    private $logger;

    public function __construct(
        ShipmentCancellationGateway $gateway,
        ShipmentCancellationClaimStore $store,
        ?ErrorLogger $logger = null
    ) {
        $this->gateway = $gateway;
        $this->store   = $store;
        $this->logger  = $logger;
    }

    public function execute(string $shipmentKey, ?DateTimeImmutable $now = null): ShipmentCancellationRecord
    {
        $now = $now ?: new DateTimeImmutable('now');
        return $this->executeClaimed($shipmentKey, $now);
    }

    private function executeClaimed(string $shipmentKey, DateTimeImmutable $now): ShipmentCancellationRecord
    {
        $store = $this->store;
        $existing = $store->find($shipmentKey);
        if (null !== $existing) {
            if ($existing->isClaimed()) {
                throw new ShipmentCancellationException('claim_conflict');
            }
            if ($existing->requiresManualAction()) {
                return $existing;
            }
            throw new ShipmentCancellationException('claim_conflict');
        }
        $claim = $store->claim($shipmentKey, $now);
        if (null === $claim) {
            $winner = $store->find($shipmentKey);
            if (null !== $winner && $winner->isClaimed()) {
                throw new ShipmentCancellationException('claim_conflict');
            }
            if (null !== $winner && $winner->requiresManualAction()) {
                return $winner;
            }
            throw new ShipmentCancellationException('claim_conflict');
        }
        try {
            $result = $this->gateway->cancel($shipmentKey);
            if (! $result->isAccepted()) {
                return $this->unknownAfterBoundary($store, $claim, 'CANCELLATION_PROVIDER_OUTCOME_UNKNOWN');
            }
            $accepted = $store->accept($claim);
            if (null !== $accepted) {
                return $accepted;
            }
            return $this->unknownAfterBoundary($store, $claim, 'CANCELLATION_ACCEPTANCE_UNPERSISTED');
        } catch (ShipmentCancellationException $exception) {
            if ('cancellation_rejected' !== $exception->getErrorCode()) {
                return $this->unknownAfterBoundary($store, $claim, 'CANCELLATION_PROVIDER_OUTCOME_UNKNOWN');
            }
            try {
                $rejected = $store->reject($claim, 'CANCELLATION_REJECTED');
                if (null !== $rejected) {
                    return $rejected;
                }
            } catch (Throwable $failure) {
                $this->report('shipment_cancellation.rejection_persist_failed', 'rejection_persist', $failure);
            }

            return $this->unknownAfterBoundary($store, $claim, 'CANCELLATION_REJECTION_UNPERSISTED');
        } catch (Throwable $exception) {
            $this->report('shipment_cancellation.provider_outcome_unknown', 'provider_cancel', $exception);
            return $this->unknownAfterBoundary($store, $claim, 'CANCELLATION_PROVIDER_OUTCOME_UNKNOWN');
        }
    }

    private function unknownAfterBoundary(
        ShipmentCancellationClaimStore $store,
        ShipmentCancellationRecord $claim,
        string $evidence
    ): ShipmentCancellationRecord {
        try {
            $unknown = $store->markUnknown($claim, $evidence);
            if (null !== $unknown) {
                return $unknown;
            }
        } catch (Throwable $failure) {
            $this->report('shipment_cancellation.unknown_persist_failed', 'unknown_persist', $failure);
        }
        try {
            $current = $store->find($claim->getShipmentKey());
            if (null !== $current && $current->requiresManualAction()) {
                return $current;
            }
        } catch (Throwable $failure) {
            $this->report('shipment_cancellation.unknown_reload_failed', 'unknown_reload', $failure);
        }
        throw new ShipmentCancellationException('manual_action_required');
    }

    private function report(string $code, string $operation, Throwable $failure): void
    {
        if (null === $this->logger) {
            return;
        }
        try {
            $this->logger->error($code, [
                'component'    => 'shipment_cancellation',
                'operation'    => $operation,
                'failure_type' => get_class($failure),
            ]);
        } catch (Throwable $loggingFailure) {
        }
    }

    /** Persisted provider history confirms cancellation even while a return is still in progress. */
    public function confirmFromPollingAttempt(ShipmentStatusPollingAttempt $attempt): ?ShipmentCancellationRecord
    {
        if (! $attempt->hasObservedCancellation()) {
            return null;
        }
        return $this->store->confirmObservedCancelled($attempt);
    }
}
