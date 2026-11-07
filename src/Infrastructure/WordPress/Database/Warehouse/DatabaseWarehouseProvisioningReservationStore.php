<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\Warehouse;

use DomainException;
use RuntimeException;
use Yandex\Delivery\WooCommerce\Domain\Dto\WarehouseCatalog\Provisioning\WarehouseCatalogCapacity;
use Yandex\Delivery\WooCommerce\Domain\Dto\WarehouseCatalog\Provisioning\WarehouseProvisioningIdentity;
use Yandex\Delivery\WooCommerce\Domain\Dto\WarehouseCatalog\Provisioning\WarehouseProvisioningMode;
use Yandex\Delivery\WooCommerce\Domain\Dto\WarehouseCatalog\Provisioning\WarehouseProvisioningOutcome;
use Yandex\Delivery\WooCommerce\Domain\Dto\WarehouseCatalog\Provisioning\WarehouseProvisioningPhase;
use Yandex\Delivery\WooCommerce\Domain\Dto\WarehouseCatalog\Provisioning\WarehouseProvisioningRequest;
use Yandex\Delivery\WooCommerce\Domain\Dto\WarehouseCatalog\Provisioning\WarehouseProvisioningReservation;
use Yandex\Delivery\WooCommerce\Domain\Dto\WarehouseCatalog\Provisioning\WarehouseProvisioningReservationResult;
use Yandex\Delivery\WooCommerce\Domain\Model\Warehouse;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\TableNames;
use Yandex\Delivery\WooCommerce\Ports\Lock;
use Yandex\Delivery\WooCommerce\Ports\WarehouseProvisioningReservationStore;
use Yandex\Delivery\WooCommerce\Ports\WarehouseRepository;

/** WordPress implementation of the durable local-only provisioning handshake. */
final class DatabaseWarehouseProvisioningReservationStore implements WarehouseProvisioningReservationStore
{
    private const LOCK_TIMEOUT_SECONDS = 10;
    /** @var \wpdb */ private $wpdb;
    /** @var string */ private $reservations;
    /** @var string */ private $warehouses;
    /** @var string */ private $siteId;
    /** @var Lock */ private $lock;

    public function __construct(
        \wpdb $wpdb,
        ?string $reservationTable,
        ?string $warehouseTable,
        ?string $siteId,
        Lock $lock
    ) {
        $this->wpdb         = $wpdb;
        $this->reservations = TableNames::validatedIdentifier(
            $reservationTable ?? $wpdb->prefix . 'ydwc_warehouse_provisioning',
        );
        $this->warehouses   = TableNames::validatedIdentifier(
            $warehouseTable ?? $wpdb->prefix . 'ydwc_warehouses',
        );
        $this->siteId       = WordPressWarehouseSiteId::resolve($wpdb, $siteId);
        $this->lock         = $lock;
    }

    public function capacity(): WarehouseCatalogCapacity
    {
        return new WarehouseCatalogCapacity($this->configuredCount(), $this->consumingCount());
    }

    public function reserve(
        WarehouseProvisioningRequest $request,
        int $leaseSeconds
    ): WarehouseProvisioningReservationResult {
        if ($leaseSeconds <= 0) {
            throw new DomainException('Reservation lease must be positive.');
        }
        return $this->locked(function () use ($request, $leaseSeconds): WarehouseProvisioningReservationResult {
            $this->reapExpired();
            if (
                WarehouseProvisioningMode::IMPORT === $request->identity()->mode()
                && $this->configuredImportExists($request->identity())
            ) {
                return new WarehouseProvisioningReservationResult(
                    WarehouseProvisioningOutcome::ALREADY_CONFIGURED,
                    null,
                    $this->capacity(),
                );
            }
            $existing = $this->byOperationKey($request->identity()->operationKey());
            if (null !== $existing) {
                return new WarehouseProvisioningReservationResult(
                    $this->outcomeFor($existing),
                    $existing,
                    $this->capacity(),
                );
            }
            $capacity = $this->capacity();
            if ($capacity->total() >= WarehouseRepository::MAX_WAREHOUSES) {
                return new WarehouseProvisioningReservationResult(
                    WarehouseProvisioningOutcome::CAPACITY_REJECTED,
                    null,
                    $capacity,
                );
            }
            $now = $this->now();
            $reservation = new WarehouseProvisioningReservation(
                bin2hex(random_bytes(32)),
                $request,
                bin2hex(random_bytes(32)),
                WarehouseProvisioningPhase::PREPARED,
                gmdate('Y-m-d H:i:s', time() + $leaseSeconds),
            );
            $this->insert($reservation, $now);
            return new WarehouseProvisioningReservationResult(
                WarehouseProvisioningOutcome::ACQUIRED,
                $reservation,
                new WarehouseCatalogCapacity($capacity->configuredRows(), $capacity->consumingReservations() + 1),
            );
        });
    }

    public function beginExecution(string $reservationId, string $ownerToken): ?WarehouseProvisioningReservation
    {
        return $this->transition(
            $reservationId,
            $ownerToken,
            WarehouseProvisioningPhase::PREPARED,
            WarehouseProvisioningPhase::EXECUTING,
            true,
        );
    }

    public function release(string $reservationId, string $ownerToken): bool
    {
        $wpdb = $this->wpdb;
        return $this->locked(function () use ($wpdb, $reservationId, $ownerToken): bool {
            $reservation = $this->byReservationId($reservationId);
            if (
                null === $reservation
                || WarehouseProvisioningPhase::PREPARED !== $reservation->phase()
                || ! hash_equals($reservation->ownerToken(), $ownerToken)
            ) {
                return false;
            }
            return 1 === $wpdb->query($wpdb->prepare(
                "DELETE FROM %i WHERE site_id = %s AND reservation_id = %s AND phase = 'PREPARED' AND owner_token = %s",
                TableNames::validatedIdentifier($this->reservations),
                $this->siteId,
                $reservationId,
                $ownerToken,
            ));
        });
    }

    public function markUnknown(string $reservationId, string $ownerToken): bool
    {
        return null !== $this->transition(
            $reservationId,
            $ownerToken,
            WarehouseProvisioningPhase::EXECUTING,
            WarehouseProvisioningPhase::UNKNOWN,
            false,
        );
    }

    public function claimReconciliation(string $reservationId, string $ownerToken): ?WarehouseProvisioningReservation
    {
        return $this->transition(
            $reservationId,
            $ownerToken,
            WarehouseProvisioningPhase::UNKNOWN,
            WarehouseProvisioningPhase::RECONCILING,
            false,
        );
    }

    public function markRetryReady(string $reservationId, string $ownerToken): bool
    {
        return null !== $this->transition(
            $reservationId,
            $ownerToken,
            WarehouseProvisioningPhase::RECONCILING,
            WarehouseProvisioningPhase::RETRY_READY,
            false,
        );
    }

    public function beginRetry(string $reservationId, string $ownerToken): ?WarehouseProvisioningReservation
    {
        return $this->transition(
            $reservationId,
            $ownerToken,
            WarehouseProvisioningPhase::RETRY_READY,
            WarehouseProvisioningPhase::EXECUTING,
            true,
        );
    }

    public function materialize(
        string $reservationId,
        string $ownerToken,
        string $phase,
        Warehouse $warehouse
    ): WarehouseProvisioningReservationResult {
        $wpdb = $this->wpdb;
        return $this->locked(function () use (
            $wpdb,
            $reservationId,
            $ownerToken,
            $phase,
            $warehouse
        ): WarehouseProvisioningReservationResult {
            $reservation = $this->byReservationId($reservationId);
            if (
                ! in_array(
                    $phase,
                    [ WarehouseProvisioningPhase::EXECUTING, WarehouseProvisioningPhase::RECONCILING ],
                    true,
                )
                || null === $reservation
                || ! hash_equals($reservation->ownerToken(), $ownerToken)
                || $reservation->phase() !== $phase
            ) {
                return new WarehouseProvisioningReservationResult(WarehouseProvisioningOutcome::CONFLICT);
            }
            if (! $this->matchesIdentity($reservation->request()->identity(), $warehouse)) {
                return new WarehouseProvisioningReservationResult(WarehouseProvisioningOutcome::CONFLICT, $reservation);
            }
            $this->upsertWarehouse($warehouse);
            $affectedRows = $wpdb->query($wpdb->prepare(
                "DELETE FROM %i WHERE site_id = %s AND reservation_id = %s AND phase = %s AND owner_token = %s",
                TableNames::validatedIdentifier($this->reservations),
                $this->siteId,
                $reservationId,
                $phase,
                $ownerToken,
            ));
            if (1 !== $affectedRows) {
                throw new RuntimeException('Could not atomically materialize the provisioning reservation.');
            }
            return new WarehouseProvisioningReservationResult(
                WarehouseProvisioningOutcome::ALREADY_CONFIGURED,
                null,
                $this->capacity(),
            );
        });
    }

    public function matchingReservation(Warehouse $warehouse): ?WarehouseProvisioningReservation
    {
        foreach ($this->readReservations() as $reservation) {
            if (
                WarehouseProvisioningPhase::consumesCapacity($reservation->phase())
                && $this->matchesIdentity($reservation->request()->identity(), $warehouse)
            ) {
                return $reservation;
            }
        }
        return null;
    }

    private function transition(
        string $reservationId,
        string $ownerToken,
        string $from,
        string $to,
        bool $withLease
    ): ?WarehouseProvisioningReservation {
        $wpdb = $this->wpdb;
        return $this->locked(function () use (
            $wpdb,
            $reservationId,
            $ownerToken,
            $from,
            $to,
            $withLease
        ): ?WarehouseProvisioningReservation {
            $reservation = $this->byReservationId($reservationId);
            if (
                null === $reservation
                || $reservation->phase() !== $from
                || ! hash_equals($reservation->ownerToken(), $ownerToken)
            ) {
                return null;
            }
            $lease = $withLease ? $reservation->leaseExpiresAtUtc() : null;
            $now = $this->now();
            $affectedRows = $wpdb->query($wpdb->prepare(
                "UPDATE %i SET phase = %s, lease_expires_at_utc = CASE WHEN %d = 1 THEN %s ELSE NULL END,"
                    . " last_reconciled_at_utc = CASE WHEN %d = 1 THEN %s ELSE last_reconciled_at_utc END,"
                    . " updated_at_utc = %s WHERE site_id = %s AND reservation_id = %s AND phase = %s AND"
                    . " owner_token = %s",
                TableNames::validatedIdentifier($this->reservations),
                $to,
                (int) (null !== $lease),
                $lease ?? '',
                (int) (WarehouseProvisioningPhase::RECONCILING === $to),
                $now,
                $now,
                $this->siteId,
                $reservationId,
                $from,
                $ownerToken,
            ));
            if (1 !== $affectedRows) {
                return null;
            }
            return new WarehouseProvisioningReservation(
                $reservationId,
                $reservation->request(),
                $ownerToken,
                $to,
                $lease,
                WarehouseProvisioningPhase::RECONCILING === $to ? $this->now() : $reservation->lastReconciledAtUtc(),
            );
        });
    }

    /** @return mixed */
    private function locked(callable $operation)
    {
        $wpdb = $this->wpdb;
        $key = 'warehouse-catalog:' . $this->siteId;
        if (! $this->lock->acquire($key, self::LOCK_TIMEOUT_SECONDS)) {
            throw new RuntimeException('Could not lock the warehouse catalog.');
        }
        $transaction = false;
        try {
            $this->assertWrite($wpdb->query('START TRANSACTION'));
            $transaction = true;
            $result = $operation();
            $this->assertWrite($wpdb->query('COMMIT'));
            return $result;
        } catch (\Throwable $exception) {
            if ($transaction) {
                $wpdb->query('ROLLBACK');
            }
            throw $exception;
        } finally {
            $this->lock->release($key);
        }
    }

    private function reapExpired(): void
    {
        $wpdb = $this->wpdb;
        $now = $this->now();
        foreach ($this->readReservations() as $reservation) {
            $lease = $reservation->leaseExpiresAtUtc();
            if (null === $lease || $lease >= $now) {
                continue;
            }
            if (WarehouseProvisioningPhase::PREPARED === $reservation->phase()) {
                $wpdb->query($wpdb->prepare(
                    "DELETE FROM %i WHERE site_id = %s AND reservation_id = %s AND phase = 'PREPARED'",
                    TableNames::validatedIdentifier($this->reservations),
                    $this->siteId,
                    $reservation->reservationId(),
                ));
            } elseif (
                in_array(
                    $reservation->phase(),
                    [ WarehouseProvisioningPhase::EXECUTING, WarehouseProvisioningPhase::RECONCILING ],
                    true,
                )
            ) {
                $wpdb->query($wpdb->prepare(
                    "UPDATE %i SET phase = 'UNKNOWN', lease_expires_at_utc = NULL, updated_at_utc = %s WHERE"
                        . " site_id = %s AND reservation_id = %s AND phase = %s",
                    TableNames::validatedIdentifier($this->reservations),
                    $now,
                    $this->siteId,
                    $reservation->reservationId(),
                    $reservation->phase(),
                ));
            }
        }
    }

    private function configuredImportExists(WarehouseProvisioningIdentity $identity): bool
    {
        foreach ($this->readWarehouseRows() as $row) {
            if (
                (string) $row['station_id'] === $identity->stationId()
                && (null === $identity->merchantId() || $identity->merchantId() === ($row['merchant_id'] ?? null))
            ) {
                return true;
            }
        }
        return false;
    }

    private function matchesIdentity(WarehouseProvisioningIdentity $identity, Warehouse $warehouse): bool
    {
        if (WarehouseProvisioningMode::CREATE === $identity->mode()) {
            return $warehouse->getMerchantId() === $identity->merchantId()
                && $warehouse->getClientWarehouseId() === $identity->clientWarehouseId();
        }
        return $warehouse->getPlatformStationId() === $identity->stationId() && (
            null === $identity->merchantId() || $warehouse->getMerchantId() === $identity->merchantId()
        );
    }

    private function configuredCount(): int
    {
        return count($this->readWarehouseRows());
    }
    private function consumingCount(): int
    {
        return count(array_filter(
            $this->readReservations(),
            static function (WarehouseProvisioningReservation $reservation): bool {
                return WarehouseProvisioningPhase::consumesCapacity($reservation->phase());
            },
        ));
    }
    private function outcomeFor(WarehouseProvisioningReservation $reservation): string
    {
        if (
            WarehouseProvisioningPhase::UNKNOWN === $reservation->phase()
            || WarehouseProvisioningPhase::RECONCILING === $reservation->phase()
        ) {
            return WarehouseProvisioningOutcome::NEEDS_RECONCILIATION;
        }
        if (WarehouseProvisioningPhase::RETRY_READY === $reservation->phase()) {
            return WarehouseProvisioningOutcome::RETRY_READY;
        }
        return WarehouseProvisioningOutcome::ACTIVE;
    }

    private function insert(WarehouseProvisioningReservation $reservation, string $now): void
    {
        $identity = $reservation->request()->identity();
        $this->assertWrite($this->wpdb->insert($this->reservations, [
            'site_id' => $this->siteId,
            'reservation_id' => $reservation->reservationId(),
            'mode' => $identity->mode(),
            'operation_key' => $identity->operationKey(),
            'intent_hash' => $reservation->request()->intentHash(),
            'merchant_id' => $identity->merchantId(),
            'client_warehouse_id' => $identity->clientWarehouseId(),
            'station_id' => $identity->stationId(),
            'phase' => $reservation->phase(),
            'owner_token' => $reservation->ownerToken(),
            'lease_expires_at_utc' => $reservation->leaseExpiresAtUtc(),
            'last_reconciled_at_utc' => $reservation->lastReconciledAtUtc(),
            'created_at_utc' => $now,
            'updated_at_utc' => $now,
        ]));
    }

    private function upsertWarehouse(Warehouse $warehouse): void
    {
        $now = $this->now();
        $existing = null;
        $hasOtherActiveDefault = false;
        foreach ($this->readWarehouseRows() as $row) {
            if ((string) $row['station_id'] === $warehouse->getPlatformStationId()) {
                $existing = $row;
                continue;
            }
            if (1 === (int) ($row['active'] ?? 0) && 1 === (int) ($row['is_default'] ?? 0)) {
                $hasOtherActiveDefault = true;
            }
        }
        $active = null === $existing ? $warehouse->isActive() : 1 === (int) ($existing['active'] ?? 0);
        $isDefault = $active && (
            (null !== $existing && 1 === (int) ($existing['is_default'] ?? 0)) || ! $hasOtherActiveDefault
        );
        $this->assertWrite($this->wpdb->replace($this->warehouses, [
            'site_id' => $this->siteId,
            'station_id' => $warehouse->getPlatformStationId(),
            'name' => (string) $warehouse->getName(),
            'client_warehouse_id' => $warehouse->getClientWarehouseId(),
            'merchant_id' => $warehouse->getMerchantId(),
            'address_json' => null === $warehouse->getAddress() ? null : json_encode($warehouse->getAddress()),
            'geo_id' => null,
            'latitude' => null === $warehouse->getGeo() ? null : $warehouse->getGeo()['latitude'],
            'longitude' => null === $warehouse->getGeo() ? null : $warehouse->getGeo()['longitude'],
            'contact_json' => null === $warehouse->getContact() ? null : json_encode($warehouse->getContact()),
            'active' => $active ? 1 : 0,
            'is_default' => $isDefault ? 1 : 0,
            'sort_order' => $existing['sort_order'] ?? $warehouse->getSort(),
            'dropoff_point_id' => $existing['dropoff_point_id'] ?? $warehouse->getDropoffPointId(),
            'provenance' => $warehouse->getProvenance(),
            'created_at_utc' => $existing['created_at_utc'] ?? $now,
            'updated_at_utc' => $now,
        ]));
    }

    /** @return WarehouseProvisioningReservation[] */
    private function readReservations(): array
    {
        $wpdb = $this->wpdb;
        $output = defined('ARRAY_A') ? ARRAY_A : 'ARRAY_A';
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM %i WHERE site_id = %s ORDER BY id ASC",
            TableNames::validatedIdentifier($this->reservations),
            $this->siteId,
        ), $output);
        if (! is_array($rows)) {
            throw new RuntimeException('Could not read warehouse provisioning reservations.');
        }
        return array_map(function (array $row): WarehouseProvisioningReservation {
            $identity = WarehouseProvisioningMode::CREATE === $row['mode'] ? WarehouseProvisioningIdentity::create(
                (string) $row['merchant_id'],
                (string) $row['client_warehouse_id'],
            ) : WarehouseProvisioningIdentity::import(
                (string) $row['station_id'],
                $this->nullable($row['merchant_id'] ?? null),
            );
            return new WarehouseProvisioningReservation(
                (string) $row['reservation_id'],
                new WarehouseProvisioningRequest($identity, (string) $row['intent_hash']),
                (string) $row['owner_token'],
                (string) $row['phase'],
                $this->nullable($row['lease_expires_at_utc'] ?? null),
                $this->nullable($row['last_reconciled_at_utc'] ?? null),
            );
        }, $rows);
    }

    private function byOperationKey(string $operationKey): ?WarehouseProvisioningReservation
    {
        foreach ($this->readReservations() as $reservation) {
            if (hash_equals($reservation->request()->identity()->operationKey(), $operationKey)) {
                return $reservation;
            }
        } return null;
    }
    private function byReservationId(string $reservationId): ?WarehouseProvisioningReservation
    {
        foreach ($this->readReservations() as $reservation) {
            if (hash_equals($reservation->reservationId(), $reservationId)) {
                return $reservation;
            }
        } return null;
    }
    /** @return array<int,array<string,mixed>> */
    private function readWarehouseRows(): array
    {
        $wpdb = $this->wpdb;
        $output = defined('ARRAY_A') ? ARRAY_A : 'ARRAY_A';
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM %i WHERE site_id = %s ORDER BY sort_order ASC, station_id ASC",
            TableNames::validatedIdentifier($this->warehouses),
            $this->siteId,
        ), $output);
        if (! is_array($rows)) {
            throw new RuntimeException('Could not read the warehouse catalog.');
        } return $rows;
    }
    private function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }
    /** @param mixed $result */ private function assertWrite($result): void
    {
        if (false === $result) {
            throw new RuntimeException('Could not persist warehouse provisioning reservation.');
        }
    }
    /** @param mixed $value */ private function nullable($value): ?string
    {
        return null === $value ? null : (string) $value;
    }
}
