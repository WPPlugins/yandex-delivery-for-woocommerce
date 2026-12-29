<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Shipment\Actions;

use DateTimeImmutable;
use Yandex\Delivery\WooCommerce\Admin\Security\AdminMutationGuard;
use Yandex\Delivery\WooCommerce\Application\Shipment\Cancel\CancelShipment;
use Yandex\Delivery\WooCommerce\Application\Shipment\Cancel\ShipmentCancellationException;
use Yandex\Delivery\WooCommerce\Application\Shipment\Cancel\ShipmentCancellationStore;
use Yandex\Delivery\WooCommerce\Application\Shipment\Status\PollShipmentStatus;
use Yandex\Delivery\WooCommerce\Application\Shipment\Status\ShipmentStatusPollingAttempt;
use Yandex\Delivery\WooCommerce\Admin\Shipment\Registry\ShipmentRegistryActionGateway;
use Yandex\Delivery\WooCommerce\Application\Shipment\Status\ShipmentStatusPollingStore;
use Yandex\Delivery\WooCommerce\Domain\Model\Shipment;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\ShipmentKey;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Shipment\Handoff\ShipmentInputException;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Logging\ShipmentFailureLog;
use Yandex\Delivery\WooCommerce\Ports\ErrorLogger;
use Yandex\Delivery\WooCommerce\Ports\ShipmentRepository;

/**
 * Public admin action boundary. Every operation authorizes before reading
 * state, and derives permissions from persisted state after any due refresh.
 */
final class ShipmentActionController implements ShipmentRegistryActionGateway
{
    public const CAPABILITY = 'manage_woocommerce';

    public const CREATE_NONCE_ACTION = 'yandex_delivery_shipment_create';
    public const RETRY_NONCE_ACTION  = 'yandex_delivery_shipment_retry';
    public const CANCEL_NONCE_ACTION = 'yandex_delivery_shipment_cancel';
    public const REFRESH_NONCE_ACTION = 'yandex_delivery_shipment_refresh';

    /** @var AdminMutationGuard */
    private $guard;

    /** @var ShipmentStatusPollingStore */
    private $pollingStore;

    /** @var PollShipmentStatus */
    private $poll;

    /** @var ManualShipmentCreator */
    private $creator;

    /** @var CancelShipment */
    private $canceller;

    /** @var ShipmentCancellationStore */
    private $cancellationStore;

    /** @var ShipmentRepository|null */
    private $shipments;

    /** @var ShipmentActionPolicy */
    private $policy;

    /** @var ErrorLogger|null */
    private $logger;

    public function __construct(
        AdminMutationGuard $guard,
        ShipmentStatusPollingStore $pollingStore,
        PollShipmentStatus $poll,
        ManualShipmentCreator $creator,
        CancelShipment $canceller,
        ShipmentCancellationStore $cancellationStore,
        ?ShipmentRepository $shipments = null,
        ?ShipmentActionPolicy $policy = null,
        ?ErrorLogger $logger = null
    ) {
        $this->guard             = $guard;
        $this->pollingStore      = $pollingStore;
        $this->poll              = $poll;
        $this->creator           = $creator;
        $this->canceller         = $canceller;
        $this->cancellationStore = $cancellationStore;
        $this->shipments         = $shipments;
        $this->policy            = $policy ?? new ShipmentActionPolicy();
        $this->logger            = $logger;
    }

    /** @param mixed $nonce */
    public function availability(ShipmentKey $shipmentKey, $nonce, DateTimeImmutable $now): ShipmentActionResult
    {
        if (! $this->authorized(self::CREATE_NONCE_ACTION, $nonce)) {
            return $this->denied();
        }

        try {
            $refreshed = false;
            return new ShipmentActionResult(true, false, null, $this->availabilityFor($shipmentKey, $now, $refreshed));
        } catch (\Throwable $exception) {
            return $this->failed(false);
        }
    }

    /** @param mixed $nonce */
    public function create(ShipmentKey $shipmentKey, $nonce, DateTimeImmutable $now): ShipmentActionResult
    {
        if (! $this->authorized(self::CREATE_NONCE_ACTION, $nonce)) {
            return $this->denied();
        }

        try {
            $refreshed    = false;
            $availability = $this->availabilityFor($shipmentKey, $now, $refreshed);
        } catch (\Throwable $exception) {
            $this->report('create_availability', $shipmentKey, $exception);
            return $this->failed(false);
        }
        if (! $availability->canCreate()) {
            return new ShipmentActionResult(true, false, 'action_unavailable', $availability);
        }

        try {
            $this->creator->create($shipmentKey->toKey());
        } catch (\Throwable $exception) {
            $this->report('create_handoff', $shipmentKey, $exception);
            $drift = $exception instanceof ShipmentInputException && 'package_drift' === $exception->getErrorCode();

            return new ShipmentActionResult(true, false, $drift ? 'package_drift' : 'handoff_rejected', $availability);
        }

        try {
            return new ShipmentActionResult(true, true, null, $this->availabilityFor($shipmentKey, $now, $refreshed));
        } catch (\Throwable $exception) {
            $this->report('create_refresh', $shipmentKey, $exception);
            return $this->failed(true);
        }
    }

    /** @param mixed $nonce */
    public function retry(ShipmentKey $shipmentKey, $nonce, DateTimeImmutable $now): ShipmentActionResult
    {
        if (! $this->authorized(self::RETRY_NONCE_ACTION, $nonce)) {
            return $this->denied();
        }

        try {
            $refreshed    = false;
            $availability = $this->availabilityFor($shipmentKey, $now, $refreshed);
        } catch (\Throwable $exception) {
            return $this->failed(false);
        }
        if (! $availability->canRetry()) {
            return new ShipmentActionResult(true, false, 'action_unavailable', $availability);
        }

        try {
            $attempt = $this->pollingStore->find($shipmentKey->toKey());
            if (null === $attempt) {
                return new ShipmentActionResult(true, false, 'action_unavailable', $availability);
            }
            $updated   = $this->poll->execute($attempt, $now);
            $refreshed = true;
            $this->canceller->confirmFromPollingAttempt($updated);
            return new ShipmentActionResult(true, true, null, $this->availabilityFor($shipmentKey, $now, $refreshed));
        } catch (\Throwable $exception) {
            return $this->failed(isset($updated));
        }
    }

    /** @param mixed $nonce */
    public function cancel(ShipmentKey $shipmentKey, $nonce, DateTimeImmutable $now): ShipmentActionResult
    {
        if (! $this->authorized(self::CANCEL_NONCE_ACTION, $nonce)) {
            return $this->denied();
        }

        try {
            $refreshed    = false;
            $availability = $this->availabilityFor($shipmentKey, $now, $refreshed);
        } catch (\Throwable $exception) {
            return $this->failed(false);
        }
        if (! $availability->canCancel()) {
            return new ShipmentActionResult(true, false, 'action_unavailable', $availability);
        }

        try {
            $record = $this->canceller->execute($shipmentKey->toKey(), $now);
        } catch (ShipmentCancellationException $exception) {
            return new ShipmentActionResult(true, false, $this->safeCode($exception->getErrorCode()), $availability);
        } catch (\Throwable $exception) {
            return new ShipmentActionResult(true, false, 'provider_failure', $availability);
        }
        if ($record->requiresManualAction()) {
            try {
                return new ShipmentActionResult(
                    true,
                    true,
                    'manual_action_required',
                    $this->availabilityFor($shipmentKey, $now, $refreshed),
                );
            } catch (\Throwable $exception) {
                return $this->failed(true);
            }
        }
        if ($record->isRejected()) {
            try {
                return new ShipmentActionResult(
                    true,
                    true,
                    'cancellation_rejected',
                    $this->availabilityFor($shipmentKey, $now, $refreshed),
                );
            } catch (\Throwable $exception) {
                return $this->failed(true);
            }
        }

        try {
            return new ShipmentActionResult(true, true, null, $this->availabilityFor($shipmentKey, $now, $refreshed));
        } catch (\Throwable $exception) {
            return $this->failed(true);
        }
    }

    /** @param mixed $nonce */
    public function refresh(ShipmentKey $shipmentKey, $nonce, DateTimeImmutable $now): ShipmentActionResult
    {
        if (! $this->authorized(self::REFRESH_NONCE_ACTION, $nonce)) {
            return $this->denied();
        }

        try {
            $refreshed = false;
            $availability = $this->availabilityFor($shipmentKey, $now, $refreshed);
            if ($refreshed) {
                return new ShipmentActionResult(true, true, null, $availability);
            }
            if (! $availability->canRefresh()) {
                return new ShipmentActionResult(true, false, 'action_unavailable', $availability);
            }
            $attempt = $this->pollingStore->find($shipmentKey->toKey());
            if (null === $attempt || $attempt->isTerminal()) {
                return new ShipmentActionResult(true, false, 'action_unavailable', $availability);
            }
            $updated = $this->poll->execute($attempt, $now);
            $refreshed = true;
            $this->canceller->confirmFromPollingAttempt($updated);

            return new ShipmentActionResult(
                true,
                true,
                null,
                $this->availabilityFor($shipmentKey, $now, $refreshed),
            );
        } catch (\Throwable $exception) {
            return $this->failed(isset($updated));
        }
    }

    /** Finalizes cancellation from persisted provider history, independently of return completion. */
    public function reconcileCancellation(ShipmentStatusPollingAttempt $attempt): void
    {
        $this->canceller->confirmFromPollingAttempt($attempt);
    }

    private function availabilityFor(
        ShipmentKey $shipmentKey,
        DateTimeImmutable $now,
        bool &$refreshed
    ): ShipmentActionAvailability {
        $serializedKey = $shipmentKey->toKey();
        $shipment      = $this->shipment($shipmentKey);
        $attempt       = $this->pollingStore->find($serializedKey);
        // A background worker may have saved cancellation evidence before reconciliation.
        if (null !== $attempt) {
            $this->canceller->confirmFromPollingAttempt($attempt);
        }
        if (null !== $attempt && ! $refreshed && $this->requiresCurrentRefresh($attempt, $now)) {
            $attempt = $this->poll->execute($attempt, $now);
            $this->canceller->confirmFromPollingAttempt($attempt);
            $refreshed = true;
        }

        $cancellation = $this->cancellationStore->find($serializedKey);

        return $this->policy->decide(
            ShipmentActionSnapshot::fromRuntime($shipment, $attempt, $cancellation),
            $now,
        );
    }

    private function shipment(ShipmentKey $shipmentKey): ?Shipment
    {
        if (null === $this->shipments) {
            return null;
        }
        return $this->shipments->find($shipmentKey);
    }

    private function requiresCurrentRefresh(?ShipmentStatusPollingAttempt $attempt, DateTimeImmutable $now): bool
    {
        if (null === $attempt || $attempt->isTerminal()) {
            return false;
        }

        return $attempt->needsRegularPoll() && $attempt->getNextPollAt() <= $now;
    }

    /** @param mixed $nonce */
    private function authorized(string $nonceAction, $nonce): bool
    {
        try {
            $result = $this->guard->authorize(self::CAPABILITY, $nonceAction, $nonce);
            return $result->isAuthorized();
        } catch (\Throwable $exception) {
            return false;
        }
    }

    private function denied(): ShipmentActionResult
    {
        return new ShipmentActionResult(false, false, 'forbidden', null);
    }

    private function failed(bool $performed): ShipmentActionResult
    {
        return new ShipmentActionResult(true, $performed, 'provider_failure', null);
    }

    private function safeCode(string $code): string
    {
        $safeCodes = [
            'forbidden',
            'action_unavailable',
            'handoff_rejected',
            'claim_conflict',
            'cancellation_rejected',
            'manual_action_required',
            'provider_failure',
        ];

        return in_array($code, $safeCodes, true) ? $code : 'provider_failure';
    }

    private function report(string $operation, ShipmentKey $key, \Throwable $failure): void
    {
        $suffix = $failure instanceof ShipmentInputException ? '_rejected' : '_failed';
        ShipmentFailureLog::write($this->logger, 'shipment_action.' . $operation . $suffix, $operation, $failure, $key);
    }
}
