<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Warehouse\Provision;

use Throwable;
use Yandex\Delivery\WooCommerce\Domain\Dto\WarehouseCatalog\Provisioning\WarehouseProvisioningIdentity;
use Yandex\Delivery\WooCommerce\Domain\Dto\WarehouseCatalog\Provisioning\WarehouseProvisioningMode;
use Yandex\Delivery\WooCommerce\Domain\Dto\WarehouseCatalog\Provisioning\WarehouseProvisioningOutcome;
use Yandex\Delivery\WooCommerce\Domain\Dto\WarehouseCatalog\Provisioning\WarehouseProvisioningPhase;
use Yandex\Delivery\WooCommerce\Domain\Dto\WarehouseCatalog\Provisioning\WarehouseProvisioningRequest;
use Yandex\Delivery\WooCommerce\Domain\Dto\WarehouseCatalog\Provisioning\WarehouseProvisioningReservation;
use Yandex\Delivery\WooCommerce\Domain\Model\Warehouse;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\Warehouse\CreateWarehouseRequest;
use Yandex\Delivery\WooCommerce\Ports\DeliveryApiHttpException;
use Yandex\Delivery\WooCommerce\Ports\ErrorLogger;
use Yandex\Delivery\WooCommerce\Ports\WarehouseApi;
use Yandex\Delivery\WooCommerce\Ports\WarehouseProvisioningReservationStore;
use Yandex\Delivery\WooCommerce\Ports\WarehouseRepository;

/** UI- and authentication-neutral warehouse provisioning and recovery core. */
final class WarehouseProvisioner
{
    private const LEASE_SECONDS = 300;
    /** @var WarehouseApi */ private $api;
    /** @var WarehouseRepository */ private $warehouses;
    /** @var WarehouseProvisioningReservationStore */ private $reservations;
    /** @var WarehouseProvisioningBindingStore */ private $bindings;
    /** @var ErrorLogger|null */ private $logger;

    public function __construct(
        WarehouseApi $api,
        WarehouseRepository $warehouses,
        WarehouseProvisioningReservationStore $reservations,
        WarehouseProvisioningBindingStore $bindings,
        ?ErrorLogger $logger = null
    ) {
        $this->api = $api;
        $this->warehouses = $warehouses;
        $this->reservations = $reservations;
        $this->bindings = $bindings;
        $this->logger = $logger;
    }

    public function create(CreateWarehouseRequest $create): WarehouseSetupResult
    {
        $request = WarehouseProvisioningRequest::fromNonSecretIntent(
            WarehouseProvisioningIdentity::create($create->getMerchantId(), $create->getClientWarehouseId()),
            $create->toPayload(),
        );
        $reserved = $this->reservations->reserve($request, self::LEASE_SECONDS);
        if (WarehouseProvisioningOutcome::ALREADY_CONFIGURED === $reserved->outcome()) {
            $this->safeClear();
            return $this->configured(null, 'create');
        }
        if (WarehouseProvisioningOutcome::ACQUIRED !== $reserved->outcome() || null === $reserved->reservation()) {
            return $this->reservationOutcome($reserved->outcome(), 'create');
        }
        $reservation = $reserved->reservation();
        if (! $this->bindPrepared($reservation)) {
            return $this->error('create', 'BINDING_FAILED');
        }
        $executing = $this->reservations->beginExecution($reservation->reservationId(), $reservation->ownerToken());
        if (null === $executing) {
            return $this->error('create', 'STALE_OWNER');
        }
        if (! $this->writeHint($reservation, WarehouseProvisioningPhase::EXECUTING)) {
            $this->reservations->markUnknown($reservation->reservationId(), $reservation->ownerToken());
            return $this->unknown('create', 'BINDING_FAILED');
        }
        return $this->callCreate($executing, $create);
    }

    public function import(string $stationId, ?string $merchantId = null): WarehouseSetupResult
    {
        $identity = WarehouseProvisioningIdentity::import($stationId, $merchantId);
        $request = WarehouseProvisioningRequest::fromNonSecretIntent($identity, $identity->canonical());
        $reserved = $this->reservations->reserve($request, self::LEASE_SECONDS);
        if (WarehouseProvisioningOutcome::ALREADY_CONFIGURED === $reserved->outcome()) {
            /* T360's idempotency result does not make a stale binding sufficient proof
             * of station, optional merchant, and API provenance. */
            try {
                $configured = $this->matching($identity, $this->api->listWarehouses($merchantId));
            } catch (Throwable $failure) {
                return $this->error('import', 'IMPORT_LOOKUP_FAILED', $failure);
            }
            if (null === $configured) {
                return $this->error('import', 'ALREADY_CONFIGURED_MISMATCH');
            }
            $this->safeClear();
            return $this->configured($configured->getPlatformStationId(), 'import');
        }
        if (WarehouseProvisioningOutcome::ACQUIRED !== $reserved->outcome() || null === $reserved->reservation()) {
            return $this->reservationOutcome($reserved->outcome(), 'import');
        }
        $reservation = $reserved->reservation();
        if (! $this->bindPrepared($reservation)) {
            return $this->error('import', 'BINDING_FAILED');
        }
        /* Import has no remote mutation.  Keep the durable reservation PREPARED
         * while proving the exact remote station; a failed lookup can safely free
         * the slot without ever entering execution. */
        try {
            $warehouse = $this->matching($identity, $this->api->listWarehouses($merchantId));
        } catch (Throwable $failure) {
            return $this->releaseWithoutRemoteCreate($reservation, 'import', 'IMPORT_LOOKUP_FAILED', $failure);
        }
        if (null === $warehouse) {
            return $this->releaseWithoutRemoteCreate($reservation, 'import', 'NOT_FOUND');
        }
        $executing = $this->reservations->beginExecution($reservation->reservationId(), $reservation->ownerToken());
        if (null === $executing) {
            return $this->error('import', 'STALE_OWNER');
        }
        if (! $this->writeHint($reservation, WarehouseProvisioningPhase::EXECUTING)) {
            $this->reservations->markUnknown($reservation->reservationId(), $reservation->ownerToken());
            return $this->unknown('import', 'BINDING_FAILED');
        }
        return $this->materialize($reservation, WarehouseProvisioningPhase::EXECUTING, $warehouse);
    }

    public function reconcile(): WarehouseSetupResult
    {
        try {
            $binding = $this->bindings->read();
        } catch (WarehouseProvisioningRecoveryCorruption $failure) {
            return $this->corrupt();
        }
        if (null === $binding) {
            return new WarehouseSetupResult('idle', null, [ 'create', 'import' ]);
        }
        $identity = $binding->identity();
        $local = $this->configuredWarehouse($identity);
        if (null !== $local) {
            $this->safeClear();
            return $this->configured($local->getPlatformStationId(), $this->mode($identity));
        }
        $mode = $this->mode($identity);
        if (WarehouseProvisioningPhase::RETRY_READY === $binding->phaseHint()) {
            return new WarehouseSetupResult('retry_ready', $mode, [ 'reconcile', 'retry' ]);
        }
        $reservation = null;
        if (WarehouseProvisioningPhase::PREPARED === $binding->phaseHint()) {
            if ($this->reservations->release($binding->reservationId(), $binding->ownerToken())) {
                $this->safeClear();
                return new WarehouseSetupResult('idle', null, [ 'create', 'import' ]);
            }
            /* The hint may lag an authoritative UNKNOWN.  Claim that crash window
             * before trying the EXECUTING -> UNKNOWN owner-CAS chain. */
            $reservation = $this->reservations->claimReconciliation($binding->reservationId(), $binding->ownerToken());
            if (
                null === $reservation
                && $this->reservations->markUnknown($binding->reservationId(), $binding->ownerToken())
            ) {
                $reservation = $this->reservations->claimReconciliation(
                    $binding->reservationId(),
                    $binding->ownerToken(),
                );
            }
        } elseif (WarehouseProvisioningPhase::EXECUTING === $binding->phaseHint()) {
            /* If markUnknown loses because the authoritative phase is already
             * UNKNOWN, the immediate claim covers the post-mark/pre-hint window. */
            $this->reservations->markUnknown($binding->reservationId(), $binding->ownerToken());
            $reservation = $this->reservations->claimReconciliation($binding->reservationId(), $binding->ownerToken());
        } elseif (WarehouseProvisioningPhase::UNKNOWN === $binding->phaseHint()) {
            $reservation = $this->reservations->claimReconciliation($binding->reservationId(), $binding->ownerToken());
        }
        if (null === $reservation) {
            return $this->error($mode, 'STALE_OWNER');
        }
        try {
            /* The binding contains only the canonical identity, never the original
             * address/contact payload required by CreateWarehouseRequest.  Listing and
             * matching both stable IDs is therefore the safe exact reconciliation. */
            $warehouse = $this->matching($identity, $this->api->listWarehouses($identity->merchantId()));
        } catch (Throwable $failure) {
            $this->reservations->markUnknown($reservation->reservationId(), $reservation->ownerToken());
            $this->writeHint($reservation, WarehouseProvisioningPhase::UNKNOWN);
            return $this->unknown($this->mode($identity), 'RECONCILIATION_FAILED', $failure);
        }
        if (
            null === $warehouse
            || ! $this->matches($identity, $warehouse)
            || Warehouse::PROVENANCE_API !== $warehouse->getProvenance()
        ) {
            if (! $this->reservations->markRetryReady($reservation->reservationId(), $reservation->ownerToken())) {
                return $this->error($this->mode($identity), 'STALE_OWNER');
            }
            $this->writeHint($reservation, WarehouseProvisioningPhase::RETRY_READY);
            return new WarehouseSetupResult(
                'retry_ready',
                $this->mode($identity),
                [ 'reconcile', 'retry' ],
                'NOT_FOUND',
            );
        }
        return $this->materialize($reservation, WarehouseProvisioningPhase::RECONCILING, $warehouse);
    }

    public function retryCreate(CreateWarehouseRequest $create): WarehouseSetupResult
    {
        try {
            $binding = $this->bindings->read();
        } catch (WarehouseProvisioningRecoveryCorruption $failure) {
            return $this->corrupt();
        }
        if (null === $binding || WarehouseProvisioningMode::CREATE !== $binding->mode()) {
            return $this->error('create', 'RETRY_NOT_READY');
        }
        $request = WarehouseProvisioningRequest::fromNonSecretIntent(
            WarehouseProvisioningIdentity::create($create->getMerchantId(), $create->getClientWarehouseId()),
            $create->toPayload(),
        );
        if (
            $binding->merchantId() !== $create->getMerchantId()
            || $binding->clientWarehouseId() !== $create->getClientWarehouseId()
            || $binding->intentHash() !== $request->intentHash()
        ) {
            return $this->error('create', 'IDENTITY_MISMATCH');
        }
        $reservation = $this->reservations->beginRetry($binding->reservationId(), $binding->ownerToken());
        if (null === $reservation) {
            return $this->error('create', 'RETRY_NOT_READY');
        }
        if (! $this->writeHint($reservation, WarehouseProvisioningPhase::EXECUTING)) {
            $this->reservations->markUnknown($reservation->reservationId(), $reservation->ownerToken());
            return $this->unknown('create', 'BINDING_FAILED');
        }
        return $this->callCreate($reservation, $create);
    }

    public function recoveryState(): WarehouseProvisioningRecoveryState
    {
        try {
            $binding = $this->bindings->read();
        } catch (WarehouseProvisioningRecoveryCorruption $failure) {
            $this->report('warehouse_provisioning.recovery_corrupt', 'recovery', $failure);
            return new WarehouseProvisioningRecoveryState(
                'recovery_corrupt',
                null,
                [ 'reconcile' ],
                'RECOVERY_CORRUPT',
            );
        }
        if (null === $binding) {
            try {
                $configured = $this->warehouses->findDefault();
            } catch (Throwable $failure) {
                $this->report('warehouse_provisioning.status_unavailable', 'recovery', $failure);
                return new WarehouseProvisioningRecoveryState('error', null, [], 'WAREHOUSE_STATUS_UNAVAILABLE');
            }
            if (null !== $configured) {
                return new WarehouseProvisioningRecoveryState(
                    'configured',
                    null,
                    [ 'create', 'import' ],
                    null,
                    $configured->getPlatformStationId(),
                );
            }
            return new WarehouseProvisioningRecoveryState('idle', null, [ 'create', 'import' ]);
        }
        $mode = WarehouseProvisioningMode::CREATE === $binding->mode() ? 'create' : 'import';
        if (WarehouseProvisioningPhase::RETRY_READY === $binding->phaseHint()) {
            return new WarehouseProvisioningRecoveryState('retry_ready', $mode, [ 'reconcile', 'retry' ]);
        }
        if (WarehouseProvisioningPhase::UNKNOWN === $binding->phaseHint()) {
            return new WarehouseProvisioningRecoveryState('unknown', $mode, [ 'reconcile' ]);
        }
        return new WarehouseProvisioningRecoveryState('pending', $mode, [ 'reconcile' ]);
    }

    private function callCreate(
        WarehouseProvisioningReservation $reservation,
        CreateWarehouseRequest $create
    ): WarehouseSetupResult {
        try {
            $warehouse = $this->api->createWarehouse($create);
        } catch (DeliveryApiHttpException $failure) {
            if (in_array($failure->getStatusCode(), [ 400, 404 ], true)) {
                return $this->releaseWithoutRemoteCreate($reservation, 'create', 'CREATE_REJECTED');
            }
            return $this->retainUnknown($reservation, 'create', 'CREATE_UNCERTAIN');
        } catch (Throwable $failure) {
            return $this->retainUnknown($reservation, 'create', 'CREATE_UNCERTAIN', $failure);
        }
        return $this->materialize($reservation, WarehouseProvisioningPhase::EXECUTING, $warehouse);
    }

    private function materialize(
        WarehouseProvisioningReservation $reservation,
        string $phase,
        Warehouse $warehouse
    ): WarehouseSetupResult {
        $identity = $reservation->request()->identity();
        if (Warehouse::PROVENANCE_API !== $warehouse->getProvenance() || ! $this->matches($identity, $warehouse)) {
            return $this->retainUnknown($reservation, $this->mode($identity), 'IDENTITY_MISMATCH');
        }
        try {
            $result = $this->reservations->materialize(
                $reservation->reservationId(),
                $reservation->ownerToken(),
                $phase,
                $warehouse,
            );
        } catch (Throwable $failure) {
            return $this->retainUnknown(
                $reservation,
                $this->mode($identity),
                'MATERIALIZATION_FAILED',
                $failure,
            );
        }
        if (WarehouseProvisioningOutcome::ALREADY_CONFIGURED !== $result->outcome()) {
            return $this->retainUnknown($reservation, $this->mode($identity), 'MATERIALIZATION_FAILED');
        }
        $this->safeClear();
        return $this->configured($warehouse->getPlatformStationId(), $this->mode($identity));
    }

    private function bindPrepared(WarehouseProvisioningReservation $reservation): bool
    {
        try {
            $this->bindings->write($this->binding($reservation, WarehouseProvisioningPhase::PREPARED));
            return true;
        } catch (Throwable $failure) {
            $this->report('warehouse_provisioning.binding_write_failed', 'binding_write', $failure);
            $this->reservations->release($reservation->reservationId(), $reservation->ownerToken());
            return false;
        }
    }
    private function writeHint(WarehouseProvisioningReservation $reservation, string $phase): bool
    {
        try {
            $this->bindings->write($this->binding($reservation, $phase));
            return true;
        } catch (Throwable $failure) {
            $this->report('warehouse_provisioning.binding_hint_failed', 'binding_hint', $failure);
            return false;
        }
    }
    private function retainUnknown(
        WarehouseProvisioningReservation $reservation,
        string $mode,
        string $code,
        ?Throwable $failure = null
    ): WarehouseSetupResult {
        $this->reservations->markUnknown($reservation->reservationId(), $reservation->ownerToken());
        $this->writeHint($reservation, WarehouseProvisioningPhase::UNKNOWN);
        return $this->unknown($mode, $code, $failure);
    }
    private function releaseWithoutRemoteCreate(
        WarehouseProvisioningReservation $reservation,
        string $mode,
        string $code,
        ?Throwable $failure = null
    ): WarehouseSetupResult {
        if ($this->reservations->release($reservation->reservationId(), $reservation->ownerToken())) {
            $this->safeClear();
            return $this->error($mode, $code, $failure);
        }
        if (null !== $failure) {
            $this->report('warehouse_provisioning.' . strtolower($code), $mode, $failure);
        }
        return $this->error($mode, 'STALE_OWNER');
    }
    private function configured(?string $stationId, string $mode): WarehouseSetupResult
    {
        return new WarehouseSetupResult('configured', $mode, [ 'create', 'import' ], null, $stationId);
    }
    private function unknown(string $mode, string $code, ?Throwable $failure = null): WarehouseSetupResult
    {
        $this->report('warehouse_provisioning.' . strtolower($code), $mode, $failure);
        return new WarehouseSetupResult('unknown', $mode, [ 'reconcile' ], $code);
    }
    private function error(string $mode, string $code, ?Throwable $failure = null): WarehouseSetupResult
    {
        $this->report('warehouse_provisioning.' . strtolower($code), $mode, $failure);
        return new WarehouseSetupResult('error', $mode, [ 'create', 'import', 'reconcile' ], $code);
    }
    private function corrupt(): WarehouseSetupResult
    {
        $this->report('warehouse_provisioning.recovery_corrupt', 'reconcile');
        return new WarehouseSetupResult('recovery_corrupt', null, [ 'reconcile' ], 'RECOVERY_CORRUPT');
    }
    private function reservationOutcome(string $outcome, string $mode): WarehouseSetupResult
    {
        return $this->error($mode, $outcome);
    }
    private function safeClear(): void
    {
        try {
            $this->bindings->clear();
        } catch (Throwable $failure) {
            $this->report('warehouse_provisioning.binding_clear_failed', 'recovery', $failure);
        }
    }

    private function report(string $code, string $operation, ?Throwable $failure = null): void
    {
        if (null === $this->logger) {
            return;
        }
        $context = [
            'component' => 'warehouse_provisioning',
            'operation' => $operation,
        ];
        if (null !== $failure) {
            $context['failure_type'] = get_class($failure);
        }
        try {
            $this->logger->error($code, $context);
        } catch (Throwable $loggingFailure) {
        }
    }
    private function mode(WarehouseProvisioningIdentity $identity): string
    {
        return WarehouseProvisioningMode::CREATE === $identity->mode() ? 'create' : 'import';
    }

    private function binding(WarehouseProvisioningReservation $reservation, string $hint): WarehouseProvisioningBinding
    {
        return WarehouseProvisioningBinding::fromReservation($reservation, $hint, gmdate('Y-m-d\TH:i:s\Z'));
    }
    /** @return Warehouse|null */
    private function configuredWarehouse(WarehouseProvisioningIdentity $identity): ?Warehouse
    {
        foreach ($this->warehouses->list() as $warehouse) {
            if ($this->matches($identity, $warehouse) && Warehouse::PROVENANCE_API === $warehouse->getProvenance()) {
                return $warehouse;
            }
        } return null;
    }
    /** @param Warehouse[] $warehouses */
    private function matching(WarehouseProvisioningIdentity $identity, array $warehouses): ?Warehouse
    {
        foreach ($warehouses as $warehouse) {
            if ($this->matches($identity, $warehouse) && Warehouse::PROVENANCE_API === $warehouse->getProvenance()) {
                return $warehouse;
            }
        } return null;
    }
    private function matches(WarehouseProvisioningIdentity $identity, Warehouse $warehouse): bool
    {
        return WarehouseProvisioningMode::CREATE === $identity->mode()
            ? $warehouse->getMerchantId() === $identity->merchantId()
            && $warehouse->getClientWarehouseId() === $identity->clientWarehouseId()
            : $warehouse->getPlatformStationId() === $identity->stationId()
            && (
                null === $identity->merchantId() || $warehouse->getMerchantId() === $identity->merchantId()
            );
    }
}
