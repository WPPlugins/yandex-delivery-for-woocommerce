<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Model;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Domain\Dto\ShipmentExecutionResult;
use Yandex\Delivery\WooCommerce\Domain\Dto\WarehouseContext;
use Yandex\Delivery\WooCommerce\Domain\Policy\PaymentDecision;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\PackageIdentity;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\ShipmentKey;

/**
 * Persisted shipment aggregate snapshot.
 */
final class Shipment
{
    /** @var ShipmentKey */
    private $key;

    /** @var PackageIdentity */
    private $packageIdentity;

    /** @var ShipmentState */
    private $state;

    /** @var PaymentDecision */
    private $paymentDecision;

    /** @var string */
    private $quoteFingerprint;

    /** @var string|null */
    private $operatorRequestId;

    /** @var string|null */
    private $offerId;

    /** @var string|null */
    private $requestId;

    /** @var string|null */
    private $trackingUrl;

    /** @var string|null */
    private $logisticsStatus;

    /** @var string|null */
    private $warehouseStationId;

    /** @var ShipmentExecutionResult[] */
    private $executionTimeline;

    /** @var string|null */
    private $recoveryEvidence;

    /** @param ShipmentExecutionResult[] $executionTimeline */
    public function __construct(
        ShipmentKey $key,
        PackageIdentity $packageIdentity,
        ShipmentState $state,
        PaymentDecision $paymentDecision,
        string $quoteFingerprint,
        ?string $operatorRequestId,
        ?string $offerId,
        ?string $requestId,
        ?string $trackingUrl,
        ?string $logisticsStatus,
        ?string $warehouseStationId = null,
        array $executionTimeline = [],
        ?string $recoveryEvidence = null
    ) {
        if ('' === $quoteFingerprint) {
            throw new InvalidArgumentException('Quote fingerprint is required.');
        }

        $this->assertPayloadMatchesState(
            $state,
            $operatorRequestId,
            $offerId,
            $requestId,
            $trackingUrl,
            $logisticsStatus,
        );

        $this->key               = $key;
        $this->packageIdentity   = $packageIdentity;
        $this->state             = $state;
        $this->paymentDecision   = $paymentDecision;
        $this->quoteFingerprint  = $quoteFingerprint;
        $this->operatorRequestId = $operatorRequestId;
        $this->offerId           = $offerId;
        $this->requestId         = $requestId;
        $this->trackingUrl       = $trackingUrl;
        $this->logisticsStatus   = $logisticsStatus;
        $this->warehouseStationId = $this->nullableNonBlank($warehouseStationId, 'Warehouse station ID');
        $this->executionTimeline  = $this->assertExecutionTimeline($executionTimeline);
        $this->recoveryEvidence   = $this->nullableNonBlank($recoveryEvidence, 'Recovery evidence');

        if ($state->requiresManualAction() && null === $this->recoveryEvidence) {
            throw new InvalidArgumentException('Recovery evidence is required when manual action is required.');
        }
        if (! $state->requiresManualAction() && $this->hasUnknownExecution()) {
            throw new InvalidArgumentException('An unknown shipment outcome requires manual action.');
        }
    }

    public function getKey(): ShipmentKey
    {
        return $this->key;
    }

    public function getPackageIdentity(): PackageIdentity
    {
        return $this->packageIdentity;
    }

    public function getState(): ShipmentState
    {
        return $this->state;
    }

    public function getPaymentDecision(): PaymentDecision
    {
        return $this->paymentDecision;
    }

    public function getQuoteFingerprint(): string
    {
        return $this->quoteFingerprint;
    }

    public function getOperatorRequestId(): ?string
    {
        return $this->operatorRequestId;
    }

    public function getOfferId(): ?string
    {
        return $this->offerId;
    }

    public function getRequestId(): ?string
    {
        return $this->requestId;
    }

    public function getTrackingUrl(): ?string
    {
        return $this->trackingUrl;
    }

    public function getLogisticsStatus(): ?string
    {
        return $this->logisticsStatus;
    }

    public function getWarehouseStationId(): ?string
    {
        return $this->warehouseStationId;
    }

    /** @return ShipmentExecutionResult[] */
    public function getExecutionTimeline(): array
    {
        return $this->executionTimeline;
    }

    public function getRecoveryEvidence(): ?string
    {
        return $this->recoveryEvidence;
    }

    /**
     * Associates the exact warehouse context used by the shipment operation.
     */
    public function withWarehouseContext(WarehouseContext $warehouse): self
    {
        return $this->copy(
            $this->state,
            $this->executionTimeline,
            $this->recoveryEvidence,
            $warehouse->getPlatformStationId(),
        );
    }

    /**
     * Records a proved state advance. An unknown result can never be advanced
     * automatically; it is persisted in the manual-action terminal state.
     */
    public function transitionTo(ShipmentState $next, ShipmentExecutionResult $result): self
    {
        if ($result->isUnknownOutcome()) {
            return $this->requireManualAction($result);
        }

        $this->state->transitionTo($next);

        return $this->copy(
            $next,
            array_merge($this->executionTimeline, [ $result ]),
            null,
            null,
            $result,
        );
    }

    /**
     * Captures a process-death or indeterminate provider outcome without
     * inventing a replay result.
     */
    public function requireManualAction(ShipmentExecutionResult $result): self
    {
        if (! $result->isUnknownOutcome()) {
            throw new InvalidArgumentException('Manual action requires an unknown execution outcome.');
        }

        $this->state->transitionTo(ShipmentState::fromString(ShipmentState::MANUAL_ACTION_REQUIRED));

        return $this->copy(
            ShipmentState::fromString(ShipmentState::MANUAL_ACTION_REQUIRED),
            array_merge($this->executionTimeline, [ $result ]),
            $result->getEvidence(),
        );
    }

    /** @param ShipmentExecutionResult[] $executionTimeline */
    private function copy(
        ShipmentState $state,
        array $executionTimeline,
        ?string $recoveryEvidence,
        ?string $warehouseStationId = null,
        ?ShipmentExecutionResult $result = null
    ): self {
        return new self(
            $this->key,
            $this->packageIdentity,
            $state,
            $this->paymentDecision,
            $this->quoteFingerprint,
            $this->operatorRequestId,
            null !== $result && null !== $result->getOfferId() ? $result->getOfferId() : $this->offerId,
            null !== $result && null !== $result->getRequestId() ? $result->getRequestId() : $this->requestId,
            null !== $result && null !== $result->getTrackingUrl() ? $result->getTrackingUrl() : $this->trackingUrl,
            null !== $result
                && null !== $result->getLogisticsStatus()
                ? $result->getLogisticsStatus()
                : $this->logisticsStatus,
            null === $warehouseStationId ? $this->warehouseStationId : $warehouseStationId,
            $executionTimeline,
            $recoveryEvidence,
        );
    }

    private function assertPayloadMatchesState(
        ShipmentState $state,
        ?string $operatorRequestId,
        ?string $offerId,
        ?string $requestId,
        ?string $trackingUrl,
        ?string $logisticsStatus
    ): void {
        if (ShipmentState::NEW !== $state->getValue() && $this->isBlank($operatorRequestId)) {
            throw new InvalidArgumentException('Operator request ID must be persisted before create.');
        }

        $statesRequiringOffer = [
            ShipmentState::OFFER_RECEIVED,
            ShipmentState::CONFIRM_SENT,
            ShipmentState::CONFIRMED,
        ];
        if (in_array($state->getValue(), $statesRequiringOffer, true) && $this->isBlank($offerId)) {
            throw new InvalidArgumentException('Offer ID is required for the current shipment state.');
        }

        if (ShipmentState::CONFIRMED !== $state->getValue()) {
            return;
        }

        if ($this->isBlank($requestId)) {
            throw new InvalidArgumentException('Request ID is required for a confirmed shipment.');
        }

        if (
            (null !== $trackingUrl && $this->isBlank($trackingUrl))
            || (null !== $logisticsStatus && $this->isBlank($logisticsStatus))
        ) {
            throw new InvalidArgumentException('Tracking URL and logistics status must be non-empty when provided.');
        }
    }

    private function isBlank(?string $value): bool
    {
        return null === $value || '' === trim($value);
    }

    private function nullableNonBlank(?string $value, string $label): ?string
    {
        if (null !== $value && $this->isBlank($value)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception data is internal; presentation adapters escape output.
            throw new InvalidArgumentException(sprintf('%s cannot be blank when provided.', $label));
        }

        return $value;
    }

    /**
     * @param mixed[] $timeline
     * @return ShipmentExecutionResult[]
     */
    private function assertExecutionTimeline(array $timeline): array
    {
        foreach ($timeline as $event) {
            if (! $event instanceof ShipmentExecutionResult) {
                throw new InvalidArgumentException('Shipment execution timeline contains an invalid event.');
            }
        }

        return array_values($timeline);
    }

    private function hasUnknownExecution(): bool
    {
        foreach ($this->executionTimeline as $event) {
            if ($event->isUnknownOutcome()) {
                return true;
            }
        }

        return false;
    }
}
