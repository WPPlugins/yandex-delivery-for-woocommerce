<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\Shipment\Execution;

use Throwable;
use Yandex\Delivery\WooCommerce\Application\Shipment\Concurrency\ShipmentLock;
use Yandex\Delivery\WooCommerce\Application\Shipment\Confirm\ConfirmationResponse;
use Yandex\Delivery\WooCommerce\Application\Shipment\Confirm\ConfirmShipmentGateway;
use Yandex\Delivery\WooCommerce\Application\Shipment\Create\CreateShipmentOffer;
use Yandex\Delivery\WooCommerce\Application\Shipment\Create\ShipmentCreateInputLoader;
use Yandex\Delivery\WooCommerce\Domain\Dto\ConfirmShipmentRequest;
use Yandex\Delivery\WooCommerce\Domain\Dto\ShipmentExecutionResult;
use Yandex\Delivery\WooCommerce\Domain\Model\Shipment;
use Yandex\Delivery\WooCommerce\Domain\Model\ShipmentState;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\ShipmentKey;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\Shipment\Confirmation\{
    ShipmentConfirmationPersistenceException,
};
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\Shipment\Confirmation\ShipmentConfirmationRecord;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\Shipment\Confirmation\WpdbShipmentConfirmationStore;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Shipment\Handoff\ShipmentInputException;
use Yandex\Delivery\WooCommerce\Ports\ErrorLogger;
use Yandex\Delivery\WooCommerce\Ports\ShipmentRepository;

/**
 * Merchant composition seam for an already-prepared shipment.  Its methods
 * intentionally accept only the durable shipment and operator identities;
 * neither offers nor provider-facing fields can arrive from a client request.
 */
final class ShipmentExecutionRuntime
{
    /** @var ShipmentCreateInputLoader */
    private $inputs;
    /** @var CreateShipmentOffer */
    private $createOffer;
    /** @var ShipmentRepository */
    private $shipments;
    /** @var WpdbShipmentConfirmationStore */
    private $confirmations;
    /** @var ConfirmShipmentGateway */
    private $confirmationGateway;
    /** @var ShipmentLock|null */
    private $createLock;
    /** @var ErrorLogger|null */
    private $logger;

    public function __construct(
        ShipmentCreateInputLoader $inputs,
        CreateShipmentOffer $createOffer,
        ShipmentRepository $shipments,
        WpdbShipmentConfirmationStore $confirmations,
        ConfirmShipmentGateway $confirmationGateway,
        ?ShipmentLock $createLock = null,
        ?ErrorLogger $logger = null
    ) {
        $this->inputs              = $inputs;
        $this->createOffer         = $createOffer;
        $this->shipments           = $shipments;
        $this->confirmations       = $confirmations;
        $this->confirmationGateway = $confirmationGateway;
        $this->createLock          = $createLock;
        $this->logger              = $logger;
    }

    public function create(string $shipmentKey, string $operatorRequestId): ShipmentExecutionRuntimeResult
    {
        $key = $this->shipmentKey($shipmentKey);
        if (null === $key || '' === trim($operatorRequestId)) {
            return new ShipmentExecutionRuntimeResult(ShipmentExecutionRuntimeResult::REJECTED, 'input_rejected');
        }

        if (null !== $this->createLock) {
            try {
                if (! $this->createLock->acquire($key)) {
                    return new ShipmentExecutionRuntimeResult(
                        ShipmentExecutionRuntimeResult::RETRYABLE_FAILURE,
                        'claim_conflict',
                    );
                }
            } catch (Throwable $exception) {
                $this->report('shipment_execution.create_lock_failed', 'create_lock', $exception);
                return new ShipmentExecutionRuntimeResult(
                    ShipmentExecutionRuntimeResult::RETRYABLE_FAILURE,
                    'persistence_failure',
                );
            }
        }

        try {
            return $this->createOwned($key, $shipmentKey, $operatorRequestId);
        } finally {
            if (null !== $this->createLock) {
                try {
                    $this->createLock->release($key);
                } catch (Throwable $ignored) {
                    $this->report('shipment_execution.create_lock_release_failed', 'create_lock_release', $ignored);
                    // The provider result and durable shipment state remain
                    // authoritative; the bounded lease will expire safely.
                }
            }
        }
    }

    private function createOwned(
        ShipmentKey $key,
        string $shipmentKey,
        string $operatorRequestId
    ): ShipmentExecutionRuntimeResult {
        $existing = $this->shipments->find($key);
        if ($existing instanceof Shipment) {
            $existingResult = $this->existingCreateResult($existing, $operatorRequestId);
            if (null !== $existingResult) {
                return $existingResult;
            }
        }

        try {
            $created = $this->createOffer->execute($this->inputs->load($shipmentKey, $operatorRequestId));
            return $this->completeCreate($created);
        } catch (ShipmentInputException $exception) {
            return new ShipmentExecutionRuntimeResult(ShipmentExecutionRuntimeResult::REJECTED, 'input_rejected');
        } catch (Throwable $exception) {
            $this->report('shipment_execution.create_failed', 'create', $exception);
            $afterFailure = $this->shipments->find($key);
            if (
                $afterFailure instanceof Shipment
                && ShipmentState::CREATE_SENT === $afterFailure->getState()->getValue()
            ) {
                return new ShipmentExecutionRuntimeResult(
                    ShipmentExecutionRuntimeResult::MANUAL_ACTION_REQUIRED,
                    'provider_outcome_unknown',
                );
            }

            // This path has no affirmative proof that createOffer was not reached.
            return new ShipmentExecutionRuntimeResult(
                ShipmentExecutionRuntimeResult::MANUAL_ACTION_REQUIRED,
                'persistence_failure',
            );
        }
    }

    public function confirm(string $shipmentKey, string $operatorRequestId): ShipmentExecutionRuntimeResult
    {
        $key = $this->shipmentKey($shipmentKey);
        if (null === $key || '' === trim($operatorRequestId)) {
            return new ShipmentExecutionRuntimeResult(ShipmentExecutionRuntimeResult::REJECTED, 'input_rejected');
        }

        try {
            $record = $this->confirmations->find($shipmentKey, $operatorRequestId);
            if (null === $record) {
                $shipment = $this->shipments->find($key);
                if (
                    ! $shipment instanceof Shipment
                    || $shipment->getOperatorRequestId() !== $operatorRequestId
                    || null === $shipment->getOfferId()
                ) {
                    return new ShipmentExecutionRuntimeResult(
                        ShipmentExecutionRuntimeResult::MANUAL_ACTION_REQUIRED,
                        'state_conflict',
                    );
                }
                if (ShipmentState::OFFER_RECEIVED !== $shipment->getState()->getValue()) {
                    return new ShipmentExecutionRuntimeResult(
                        ShipmentExecutionRuntimeResult::MANUAL_ACTION_REQUIRED,
                        $shipment->getState()->requiresManualAction()
                            || ShipmentState::CONFIRM_SENT === $shipment->getState()->getValue()
                            ? 'provider_outcome_unknown'
                            : 'state_conflict',
                    );
                }
                $record = $this->confirmations->ensureReady($shipmentKey, $operatorRequestId, $shipment->getOfferId());
            }
            if ($record->getShipmentKey() !== $shipmentKey || $record->getOperatorRequestId() !== $operatorRequestId) {
                return new ShipmentExecutionRuntimeResult(
                    ShipmentExecutionRuntimeResult::MANUAL_ACTION_REQUIRED,
                    'state_conflict',
                );
            }
            if (ShipmentConfirmationRecord::CONFIRMED === $record->getState()) {
                return $this->completedConfirmation($record);
            }
            if (
                ShipmentConfirmationRecord::REQUEST_SENT === $record->getState()
                || ShipmentConfirmationRecord::MANUAL_ACTION_REQUIRED === $record->getState()
            ) {
                return new ShipmentExecutionRuntimeResult(
                    ShipmentExecutionRuntimeResult::MANUAL_ACTION_REQUIRED,
                    'claim_conflict',
                );
            }
        } catch (Throwable $exception) {
            $this->report('shipment_execution.confirmation_load_failed', 'confirmation_load', $exception);
            return new ShipmentExecutionRuntimeResult(
                ShipmentExecutionRuntimeResult::RETRYABLE_FAILURE,
                'persistence_failure',
            );
        }

        try {
            $sent = $this->confirmations->claimRequestSent($record);
            if (null === $sent) {
                return new ShipmentExecutionRuntimeResult(
                    ShipmentExecutionRuntimeResult::MANUAL_ACTION_REQUIRED,
                    'claim_conflict',
                );
            }
        } catch (Throwable $exception) {
            $this->report('shipment_execution.confirmation_claim_failed', 'confirmation_claim', $exception);
            return new ShipmentExecutionRuntimeResult(
                ShipmentExecutionRuntimeResult::MANUAL_ACTION_REQUIRED,
                'persistence_failure',
            );
        }

        try {
            $response = $this->confirmationGateway->confirm(
                new ConfirmShipmentRequest(
                    $key,
                    $sent->getOperatorRequestId(),
                    $sent->getOfferId(),
                ),
            );
        } catch (ProviderFailureBeforeSend $exception) {
            try {
                if (null !== $this->confirmations->releaseProvenPreIoFailure($sent)) {
                    return new ShipmentExecutionRuntimeResult(
                        ShipmentExecutionRuntimeResult::RETRYABLE_FAILURE,
                        'provider_failure_before_send',
                    );
                }
            } catch (Throwable $ignored) {
                $this->report('shipment_execution.confirmation_release_failed', 'confirmation_release', $ignored);
                return new ShipmentExecutionRuntimeResult(
                    ShipmentExecutionRuntimeResult::MANUAL_ACTION_REQUIRED,
                    'persistence_failure',
                );
            }
            return new ShipmentExecutionRuntimeResult(
                ShipmentExecutionRuntimeResult::MANUAL_ACTION_REQUIRED,
                'claim_conflict',
            );
        } catch (Throwable $exception) {
            $this->report('shipment_execution.confirm_failed', 'confirm', $exception);
            return $this->manualAfterSent(
                $sent,
                'Provider result was not observed after confirmation request.',
                'provider_outcome_unknown',
            );
        }

        try {
            $confirmed = $this->confirmations->confirm($sent, $response);
            if (null === $confirmed) {
                return $this->manualAfterSent(
                    $sent,
                    'Provider response was observed but confirmation persistence did not complete.',
                    'persistence_failure',
                );
            }
            return $this->completedConfirmation($confirmed, $response);
        } catch (Throwable $exception) {
            $this->report('shipment_execution.confirmation_persist_failed', 'confirmation_persist', $exception);
            return $this->manualAfterSent(
                $sent,
                'Provider response was observed but confirmation persistence did not complete.',
                'persistence_failure',
            );
        }
    }

    private function completeCreate(Shipment $shipment): ShipmentExecutionRuntimeResult
    {
        if (null === $shipment->getOfferId() || null === $shipment->getOperatorRequestId()) {
            return new ShipmentExecutionRuntimeResult(ShipmentExecutionRuntimeResult::REJECTED, 'state_conflict');
        }
        try {
            $this->confirmations->ensureReady(
                $shipment->getKey()->toKey(),
                $shipment->getOperatorRequestId(),
                $shipment->getOfferId(),
            );
        } catch (Throwable $exception) {
            $this->report('shipment_execution.confirmation_prepare_failed', 'confirmation_prepare', $exception);
            return new ShipmentExecutionRuntimeResult(
                ShipmentExecutionRuntimeResult::MANUAL_ACTION_REQUIRED,
                'persistence_failure',
            );
        }
        $timeline = $shipment->getExecutionTimeline();
        $result   = empty($timeline) ? ShipmentExecutionResult::proven(
            'CREATE_RESPONSE_OBSERVED',
            'CREATE_RESPONSE_OBSERVED',
            $shipment->getOfferId(),
        ) : end($timeline);

        return new ShipmentExecutionRuntimeResult(ShipmentExecutionRuntimeResult::COMPLETED, null, $result);
    }

    private function existingCreateResult(
        Shipment $shipment,
        string $operatorRequestId
    ): ?ShipmentExecutionRuntimeResult {
        $state = $shipment->getState()->getValue();
        if (null !== $shipment->getOperatorRequestId() && $shipment->getOperatorRequestId() !== $operatorRequestId) {
            return new ShipmentExecutionRuntimeResult(
                ShipmentExecutionRuntimeResult::MANUAL_ACTION_REQUIRED,
                'state_conflict',
            );
        }
        if (ShipmentState::CREATE_SENT === $state || ShipmentState::MANUAL_ACTION_REQUIRED === $state) {
            return new ShipmentExecutionRuntimeResult(
                ShipmentExecutionRuntimeResult::MANUAL_ACTION_REQUIRED,
                'provider_outcome_unknown',
            );
        }
        if (
            in_array(
                $state,
                [ ShipmentState::OFFER_RECEIVED, ShipmentState::CONFIRM_SENT, ShipmentState::CONFIRMED ],
                true,
            )
        ) {
            return null !== $shipment->getOfferId()
                ? $this->completeCreate($shipment)
                : new ShipmentExecutionRuntimeResult(
                    ShipmentExecutionRuntimeResult::MANUAL_ACTION_REQUIRED,
                    'state_conflict',
                );
        }
        if (ShipmentState::NEW !== $state) {
            return new ShipmentExecutionRuntimeResult(
                ShipmentExecutionRuntimeResult::MANUAL_ACTION_REQUIRED,
                'state_conflict',
            );
        }

        return null;
    }

    private function completedConfirmation(
        ShipmentConfirmationRecord $record,
        ?ConfirmationResponse $response = null
    ): ShipmentExecutionRuntimeResult {
        $key      = $this->shipmentKey($record->getShipmentKey());
        $shipment = null === $key ? null : $this->shipments->find($key);
        $tracking = $response
            ? $response->getTrackingUrl()
            : ($shipment instanceof Shipment
            ? $shipment->getTrackingUrl()
            : null);
        $status   = $response
            ? $response->getLogisticsStatus()
            : ($shipment instanceof Shipment
            ? $shipment->getLogisticsStatus()
            : null);
        $evidence = $record->getEvidenceCode();

        return new ShipmentExecutionRuntimeResult(
            ShipmentExecutionRuntimeResult::COMPLETED,
            null,
            ShipmentExecutionResult::proven(
                'CONFIRM_RESPONSE_OBSERVED',
                null !== $evidence && '' !== $evidence ? $evidence : 'CONFIRM_RESPONSE_OBSERVED',
                $record->getOfferId(),
                $record->getRequestId(),
                $tracking,
                $status,
            ),
        );
    }

    private function manualAfterSent(
        ShipmentConfirmationRecord $sent,
        string $evidence,
        string $code
    ): ShipmentExecutionRuntimeResult {
        try {
            $this->confirmations->requireManualAction($sent, $evidence);
        } catch (Throwable $ignored) {
            $this->report('shipment_execution.manual_state_failed', 'manual_state', $ignored);
            return new ShipmentExecutionRuntimeResult(
                ShipmentExecutionRuntimeResult::MANUAL_ACTION_REQUIRED,
                'persistence_failure',
            );
        }
        return new ShipmentExecutionRuntimeResult(ShipmentExecutionRuntimeResult::MANUAL_ACTION_REQUIRED, $code);
    }

    private function shipmentKey(string $serialized): ?ShipmentKey
    {
        try {
            return ShipmentKey::fromKey($serialized);
        } catch (\InvalidArgumentException $exception) {
            return null;
        }
    }

    private function report(string $code, string $operation, Throwable $failure): void
    {
        if (null === $this->logger) {
            return;
        }
        try {
            $this->logger->error(
                $code,
                [
                    'component'    => 'shipment_execution',
                    'operation'    => $operation,
                    'failure_type' => get_class($failure),
                ],
            );
        } catch (Throwable $loggingFailure) {
        }
    }
}
