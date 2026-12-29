<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\Shipment\Execution;

use DateTimeImmutable;
use Throwable;
use Yandex\Delivery\WooCommerce\Application\Shipment\Concurrency\ShipmentLock;
use Yandex\Delivery\WooCommerce\Application\Shipment\Confirm\ConfirmationRejected;
use Yandex\Delivery\WooCommerce\Application\Shipment\Confirm\ConfirmationResponse;
use Yandex\Delivery\WooCommerce\Application\Shipment\Confirm\ConfirmShipmentGateway;
use Yandex\Delivery\WooCommerce\Application\Shipment\Create\CreateShipmentOffer;
use Yandex\Delivery\WooCommerce\Application\Shipment\Create\ShipmentCreateInputLoader;
use Yandex\Delivery\WooCommerce\Domain\Dto\ConfirmShipmentRequest;
use Yandex\Delivery\WooCommerce\Domain\Dto\Offer;
use Yandex\Delivery\WooCommerce\Domain\Dto\ShipmentExecutionResult;
use Yandex\Delivery\WooCommerce\Domain\Model\Shipment;
use Yandex\Delivery\WooCommerce\Domain\Model\ShipmentState;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\ShipmentKey;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\Shipment\Confirmation\{
    ShipmentConfirmationPersistenceException,
};
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\Shipment\Confirmation\ShipmentConfirmationRecord;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\Shipment\Confirmation\WpdbShipmentConfirmationStore;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Settings\ContractActivation;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Shipment\Handoff\ShipmentInputException;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Logging\ShipmentFailureLog;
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

    private ?LazyDeliveryApi $api;

    public function __construct(
        ShipmentCreateInputLoader $inputs,
        CreateShipmentOffer $createOffer,
        ShipmentRepository $shipments,
        WpdbShipmentConfirmationStore $confirmations,
        ConfirmShipmentGateway $confirmationGateway,
        ?ShipmentLock $createLock = null,
        ?ErrorLogger $logger = null,
        ?LazyDeliveryApi $api = null
    ) {
        $this->inputs              = $inputs;
        $this->createOffer         = $createOffer;
        $this->shipments           = $shipments;
        $this->confirmations       = $confirmations;
        $this->confirmationGateway = $confirmationGateway;
        $this->createLock          = $createLock;
        $this->logger              = $logger;
        $this->api                 = $api;
    }

    public function create(string $shipmentKey, string $operatorRequestId): ShipmentExecutionRuntimeResult
    {
        $key = $this->shipmentKey($shipmentKey);
        if (null === $key || '' === trim($operatorRequestId)) {
            return new ShipmentExecutionRuntimeResult(ShipmentExecutionRuntimeResult::REJECTED, 'input_rejected');
        }

        return $this->underLock($key, function () use ($key, $shipmentKey, $operatorRequestId) {
            return $this->createOwned($key, $shipmentKey, $operatorRequestId);
        });
    }

    private function underLock(ShipmentKey $key, callable $operation): ShipmentExecutionRuntimeResult
    {
        $lock = $this->createLock;
        $locked = false;
        try {
            if (null !== $lock && ! ($locked = $lock->acquire($key))) {
                return new ShipmentExecutionRuntimeResult(
                    ShipmentExecutionRuntimeResult::RETRYABLE_FAILURE,
                    'claim_conflict',
                );
            }

            return $operation();
        } catch (Throwable $exception) {
            $this->report('shipment_execution.operation_failed', 'execution', $exception);
            return $this->failure('persistence_failure');
        } finally {
            if ($locked && null !== $lock) {
                try {
                    $lock->release($key);
                } catch (Throwable $exception) {
                    $this->report('shipment_execution.lock_release_failed', 'lock_release', $exception);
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
            $input = $this->inputs->load($shipmentKey, $operatorRequestId);
            $account = null === $this->api ? null : $this->api->accountFingerprint();
            $created = $this->createOffer->execute(
                $input,
                function (string $offerId, ?Offer $offer) use ($shipmentKey, $operatorRequestId, $account): void {
                    $this->confirmations->ensureReady($shipmentKey, $operatorRequestId, $offerId, $account, $offer);
                },
            );
            return $this->completeCreate($created);
        } catch (ShipmentInputException $exception) {
            $this->report('shipment_execution.input_rejected', 'create', $exception, $key);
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

        return $this->underLock($key, function () use ($key, $shipmentKey, $operatorRequestId) {
            return $this->confirmOwned($key, $shipmentKey, $operatorRequestId);
        });
    }

    private function confirmOwned(
        ShipmentKey $key,
        string $shipmentKey,
        string $operatorRequestId
    ): ShipmentExecutionRuntimeResult {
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
            if (ShipmentConfirmationRecord::READY !== $record->getState()) {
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

        $account = null === $this->api ? null : $this->api->accountFingerprint();
        if (null !== $record->getAccountFingerprint() && $account !== $record->getAccountFingerprint()) {
            return $this->failure('account_changed');
        }
        return $this->sendConfirmation($key, $record, false, $account);
    }

    public function continuation(?Shipment $shipment): ?ShipmentConfirmationRecord
    {
        if (
            null === $shipment || null === $shipment->getOperatorRequestId() || null === $shipment->getOfferId()
            || ! in_array($shipment->getState()->getValue(), [
                ShipmentState::MANUAL_ACTION_REQUIRED,
                ShipmentState::CONFIRM_SENT,
            ], true)
        ) {
            return null;
        }
        $record = $this->confirmations->find($shipment->getKey()->toKey(), $shipment->getOperatorRequestId());
        if (null === $record || $record->getOfferId() !== $shipment->getOfferId()) {
            return null;
        }
        return in_array($record->getState(), [
            ShipmentConfirmationRecord::REJECTED,
            ShipmentConfirmationRecord::REVIEW,
            ShipmentConfirmationRecord::REQUEST_SENT,
            ShipmentConfirmationRecord::MANUAL_ACTION_REQUIRED,
        ], true) ? $record : null;
    }

    public function continueShipment(
        ShipmentKey $key,
        int $version,
        DateTimeImmutable $now
    ): ShipmentExecutionRuntimeResult {
        return $this->underLock($key, function () use ($key, $version, $now) {
            $shipment = $this->shipments->find($key);
            $record = $this->continuation($shipment);
            $api = $this->api;
            if (null === $shipment || null === $record || null === $api || $version !== $record->getRowVersion()) {
                return $this->failure('state_conflict');
            }

            $account = $api->accountFingerprint();
            if (null !== $record->getAccountFingerprint() && $account !== $record->getAccountFingerprint()) {
                return $this->failure('account_changed');
            }

            if (
                in_array($record->getState(), [
                    ShipmentConfirmationRecord::REQUEST_SENT,
                    ShipmentConfirmationRecord::MANUAL_ACTION_REQUIRED,
                ], true)
            ) {
                return $this->reconcile($shipment, $record, $api);
            }

            $offer = $record->getOffer();
            $expiresAt = null === $offer ? null : $offer->getExpiresAt();
            if (
                ConfirmationRejected::EXPIRED === $record->getEvidenceCode()
                || (null !== $expiresAt && $expiresAt <= $now->getTimestamp())
            ) {
                return $this->refreshOffer($key, $record, $account, $api);
            }
            if (ShipmentConfirmationRecord::REVIEW === $record->getState() && ! $this->hasOfferTerms($offer)) {
                return $this->failure('offer_terms_unavailable');
            }
            $result = $this->sendConfirmation($key, $record, true, $account);
            if (ConfirmationRejected::EXPIRED !== $result->getErrorCode()) {
                return $result;
            }

            $rejected = $this->confirmations->find($record->getShipmentKey(), $record->getOperatorRequestId());
            return null === $rejected
                ? $this->failure('state_conflict')
                : $this->refreshOffer($key, $rejected, $account, $api);
        });
    }

    private function refreshOffer(
        ShipmentKey $key,
        ShipmentConfirmationRecord $record,
        string $account,
        LazyDeliveryApi $api
    ): ShipmentExecutionRuntimeResult {
        $record = $this->confirmations->claimContinuation($record);
        if (null === $record) {
            return $this->failure('claim_conflict');
        }
        try {
            $input = $this->inputs->load($record->getShipmentKey(), $record->getOperatorRequestId());
            $offer = $api->createOffer($input);
        } catch (ShipmentInputException $exception) {
            $this->report('shipment_execution.input_rejected', 'refresh_offer', $exception, $key);
            return $this->failure('input_rejected');
        } catch (Throwable $exception) {
            $this->report('shipment_execution.refresh_offer_failed', 'refresh_offer', $exception);
            return $this->failure('offer_refresh_failed');
        }

        if (! $this->hasOfferTerms($offer)) {
            return $this->failure('offer_terms_unavailable');
        }
        $replacement = $this->confirmations->replaceRejectedOffer($record, $offer);
        if (null === $replacement) {
            return $this->failure('claim_conflict');
        }
        $previous = $record->getOffer();
        $previousPrice = null === $previous ? null : $previous->getPrice();
        $newPrice = $offer->getPrice();
        if (
            ShipmentConfirmationRecord::REVIEW === $record->getState()
            || null === $previous || null === $previousPrice || null === $newPrice
            || ! $newPrice->equals($previousPrice)
            || $offer->getIntervals() !== $previous->getIntervals()
        ) {
            return $this->failure('offer_review');
        }

        return $this->sendConfirmation($key, $replacement, true, $account);
    }

    private function hasOfferTerms(?Offer $offer): bool
    {
        return null !== $offer && null !== $offer->getPrice() && isset($offer->getIntervals()['delivery_interval']);
    }

    private function reconcile(
        Shipment $shipment,
        ShipmentConfirmationRecord $record,
        LazyDeliveryApi $api
    ): ShipmentExecutionRuntimeResult {
        $station = $shipment->getWarehouseStationId();
        $legacy = null === $record->getAccountFingerprint();
        if ($legacy && null === $station) {
            // Older records have no account fingerprint. Require the saved source station as additional evidence.
            return $this->failure('provider_outcome_unknown');
        }
        $record = $this->confirmations->claimContinuation($record);
        if (null === $record) {
            return $this->failure('claim_conflict');
        }
        try {
            $result = $api->reconcileByOperatorRequestId($record->getOperatorRequestId());
        } catch (Throwable $exception) {
            $this->report('shipment_execution.reconciliation_failed', 'reconciliation', $exception);
            return $this->failure('provider_outcome_unknown');
        }
        $match = $result->getConfirmedShipment();
        if (null === $match || ($legacy && $station !== $result->getSourceStationId())) {
            return $this->failure('provider_outcome_unknown');
        }
        $response = new ConfirmationResponse($match->getRequestId(), 'REQUEST_CODE_MATCHED');
        $confirmed = $this->confirmations->confirm($record, $response);
        return null === $confirmed ? $this->failure('claim_conflict') : $this->completedConfirmation($confirmed);
    }

    private function sendConfirmation(
        ShipmentKey $key,
        ShipmentConfirmationRecord $record,
        bool $merchantContinuation,
        ?string $account
    ): ShipmentExecutionRuntimeResult {
        try {
            $sent = $this->confirmations->claimRequestSent($record, $merchantContinuation, $account);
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
                $restored = $this->confirmations->releaseProvenPreIoFailure(
                    $sent,
                    $merchantContinuation ? $record : null,
                );
                if (null !== $restored) {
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
        } catch (ConfirmationRejected $exception) {
            $reason = $exception->getMessage();
            if (in_array($reason, ConfirmationRejected::reasons(), true)) {
                $this->confirmations->requireManualAction($sent, $reason, true);
                if (ConfirmationRejected::CONTRACT === $reason) {
                    ContractActivation::record($account, true);
                }
                return $this->failure($reason);
            }
            return $this->manualAfterSent($sent, 'MANUAL_ACTION_REQUIRED', 'provider_outcome_unknown');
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
            ContractActivation::record($account, false);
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

    private function failure(string $code): ShipmentExecutionRuntimeResult
    {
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

    private function report(
        string $code,
        string $operation,
        Throwable $failure,
        ?ShipmentKey $key = null
    ): void {
        ShipmentFailureLog::write($this->logger, $code, $operation, $failure, $key);
    }
}
