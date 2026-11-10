<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\Warehouse;

use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\TableNames;
use DomainException;
use RuntimeException;
use Yandex\Delivery\WooCommerce\Application\Warehouse\Manage\WarehouseManagementException;
use Yandex\Delivery\WooCommerce\Application\Warehouse\Manage\WarehouseReferenceLookup;
use Yandex\Delivery\WooCommerce\Application\Warehouse\Policy\WarehouseCatalogPolicy;
use Yandex\Delivery\WooCommerce\Domain\Dto\WarehouseCatalog\WarehouseCatalog;
use Yandex\Delivery\WooCommerce\Domain\Dto\WarehouseCatalog\Provisioning\WarehouseCatalogCapacity;
use Yandex\Delivery\WooCommerce\Domain\Dto\WarehouseCatalog\Provisioning\WarehouseProvisioningMode;
use Yandex\Delivery\WooCommerce\Domain\Dto\WarehouseCatalog\Provisioning\WarehouseProvisioningPhase;
use Yandex\Delivery\WooCommerce\Domain\Model\Warehouse;
use Yandex\Delivery\WooCommerce\Ports\Lock;
use Yandex\Delivery\WooCommerce\Ports\WarehouseDropoffAssignmentRepository;

/** Durable, site-scoped warehouse catalog. Every mutation is lock + transaction. */
final class DatabaseWarehouseRepository implements WarehouseDropoffAssignmentRepository
{
    private const LOCK_TIMEOUT_SECONDS = 10;
    /** @var \wpdb */ private $wpdb;
    /** @var string */ private $table;
    /** @var string */ private $siteId;
    /** @var Lock|null */ private $lock;
    /** @var string */ private $provisioningTable;
    /** @var WarehouseCatalogPolicy */ private $policy;
    /** @var WarehouseReferenceLookup */ private $references;

    public function __construct(
        \wpdb $wpdb,
        ?string $table = null,
        ?string $siteId = null,
        ?Lock $lock = null,
        ?WarehouseCatalogPolicy $policy = null,
        ?string $provisioningTable = null,
        ?WarehouseReferenceLookup $references = null
    ) {
        $this->wpdb = $wpdb;
        $this->table = $table ?? $wpdb->prefix . 'ydwc_warehouses';
        $this->siteId = WordPressWarehouseSiteId::resolve($wpdb, $siteId);
        $this->lock = $lock;
        $this->policy = $policy ?? new WarehouseCatalogPolicy();
        $this->provisioningTable = $provisioningTable ?? $wpdb->prefix . 'ydwc_warehouse_provisioning';
        $this->references = $references ?? new WordPressWarehouseReferenceLookup($wpdb, $this->siteId);
    }

    public function find(string $stationId): ?Warehouse
    {
        foreach ($this->readAll() as $warehouse) {
            if ($warehouse->getPlatformStationId() === $stationId) {
                return $warehouse;
            }
        }
        return null;
    }

    public function findDefault(): ?Warehouse
    {
        foreach ($this->readAll() as $warehouse) {
            if ($warehouse->isDefault() && $warehouse->isActive()) {
                return $warehouse;
            }
        }
        return null;
    }

    /** @return Warehouse[] */
    public function list(): array
    {
        return $this->readAll();
    }
    public function count(): int
    {
        return count($this->readAll());
    }
    public function catalog(): WarehouseCatalog
    {
        $warehouses = $this->readAll();
        return new WarehouseCatalog($warehouses, $this->policy->state($warehouses));
    }
    public function capacity(): WarehouseCatalogCapacity
    {
        return new WarehouseCatalogCapacity($this->count(), $this->consumingReservationCount());
    }

    public function replaceDefault(Warehouse $warehouse): void
    {
        $this->mutate(function (array $warehouses) use ($warehouse): array {
            $this->assertNewRowAllowed($warehouses, $warehouse);
            $replacement = $warehouse->withLocalConfiguration(
                $warehouse->isActive(),
                true,
                $warehouse->getSort(),
                $warehouse->getDropoffPointId(),
            );

            return $this->normalise($this->replace($warehouses, $replacement));
        });
    }

    public function save(Warehouse $warehouse): Warehouse
    {
        $this->mutate(function (array $warehouses) use ($warehouse): array {
            $this->assertNewRowAllowed($warehouses, $warehouse);
            return $this->normalise($this->replace($warehouses, $warehouse));
        });
        $saved = $this->find($warehouse->getPlatformStationId());
        if (null === $saved) {
            throw new RuntimeException('Warehouse was not saved.');
        }
        return $saved;
    }

    public function update(string $stationId, Warehouse $warehouse): Warehouse
    {
        if ($stationId !== $warehouse->getPlatformStationId()) {
            throw new DomainException('Warehouse station_id is immutable.');
        }
        $saved = null;
        $this->mutate(function (array $warehouses) use ($stationId, $warehouse, &$saved): array {
            if (null === $this->byId($warehouses, $stationId)) {
                throw new DomainException('Warehouse does not exist in this site catalog.');
            }
            $updated = $this->normalise($this->replace($warehouses, $warehouse));
            $saved = $this->byId($updated, $stationId);
            return $updated;
        });
        if (! $saved instanceof Warehouse) {
            throw new RuntimeException('Warehouse was not updated.');
        }
        return $saved;
    }

    public function compareAndSetDropoff(
        string $stationId,
        ?string $expectedPointId,
        ?string $replacementPointId
    ): Warehouse {
        $saved = null;
        $this->mutate(function (array $warehouses) use (
            $stationId,
            $expectedPointId,
            $replacementPointId,
            &$saved
        ): array {
            $current = $this->required($warehouses, $stationId);
            if (! $this->sameNullable($expectedPointId, $current->getDropoffPointId())) {
                throw new DomainException('The warehouse drop-off assignment changed concurrently.');
            }
            $saved = $current->withLocalConfiguration(
                $current->isActive(),
                $current->isDefault(),
                $current->getSort(),
                $replacementPointId,
            );

            return $this->replace($warehouses, $saved);
        });
        if (! $saved instanceof Warehouse) {
            throw new RuntimeException('Warehouse drop-off assignment was not updated.');
        }

        return $saved;
    }

    public function setDefault(string $stationId): Warehouse
    {
        $this->mutate(function (array $warehouses) use ($stationId): array {
            $selected = $this->byId($warehouses, $stationId);
            if (null === $selected || ! $selected->isActive()) {
                throw new DomainException('The default warehouse must be active in this site catalog.');
            }
            return array_map(static function (Warehouse $warehouse) use ($stationId): Warehouse {
                return $warehouse->withLocalConfiguration(
                    $warehouse->isActive(),
                    $warehouse->isActive()
                        && hash_equals($stationId, $warehouse->getPlatformStationId()),
                    $warehouse->getSort(),
                    $warehouse->getDropoffPointId(),
                );
            }, $warehouses);
        });
        $saved = $this->find($stationId);
        if (null === $saved) {
            throw new RuntimeException('Default warehouse was not saved.');
        }
        return $saved;
    }

    public function deactivate(string $stationId, ?string $replacementStationId = null): void
    {
        $this->mutate(function (array $warehouses) use ($stationId, $replacementStationId): array {
            $current = $this->required($warehouses, $stationId);
            $changed = $this->replace(
                $warehouses,
                $current->withLocalConfiguration(false, false, $current->getSort(), $current->getDropoffPointId()),
            );
            if ($current->isDefault() || $this->hasNoActiveDefault($changed)) {
                $replacement = $this->policy->promotion($changed, $replacementStationId);
                $changed = $this->replace(
                    $changed,
                    $replacement->withLocalConfiguration(
                        true,
                        true,
                        $replacement->getSort(),
                        $replacement->getDropoffPointId(),
                    ),
                );
            }
            return $this->normalise($changed);
        });
    }

    public function delete(string $stationId, ?string $replacementStationId = null): void
    {
        $this->mutate(function (array $warehouses) use ($stationId, $replacementStationId): array {
            $current = $this->required($warehouses, $stationId);
            $this->assertDeletionAllowed($current, null !== $replacementStationId);
            if (1 === count($warehouses)) {
                throw new DomainException('Only deleteLastAndDisable may remove the final local warehouse.');
            }
            $changed = array_values(array_filter(
                $warehouses,
                static function (Warehouse $warehouse) use ($stationId): bool {
                    return $warehouse->getPlatformStationId() !== $stationId;
                },
            ));
            if ($current->isActive() && ($current->isDefault() || $this->hasNoActiveDefault($changed))) {
                $replacement = $this->policy->promotion($changed, $replacementStationId);
                $changed = $this->replace(
                    $changed,
                    $replacement->withLocalConfiguration(
                        true,
                        true,
                        $replacement->getSort(),
                        $replacement->getDropoffPointId(),
                    ),
                );
            }
            return $this->normalise($changed);
        });
    }

    public function deleteLastAndDisable(string $stationId): void
    {
        $this->mutate(function (array $warehouses) use ($stationId): array {
            $current = $this->byId($warehouses, $stationId);
            if (1 !== count($warehouses) || null === $current) {
                throw new DomainException('Explicit final disable only removes the final local warehouse.');
            }
            $this->assertDeletionAllowed($current);
            return [];
        });
    }

    public function disable(): void
    {
        $this->mutate(function (array $warehouses): array {
            return array_map(static function (Warehouse $warehouse): Warehouse {
                return $warehouse->withLocalConfiguration(
                    false,
                    false,
                    $warehouse->getSort(),
                    $warehouse->getDropoffPointId(),
                );
            }, $warehouses);
        });
    }

    /** @param Warehouse[] $warehouses */
    public function synchronize(array $warehouses): void
    {
        $this->mutate(function (array $local) use ($warehouses): array {
            $remoteIds = [];
            foreach ($warehouses as $remote) {
                if (! $remote instanceof Warehouse) {
                    throw new DomainException('Warehouse sync input is invalid.');
                }
                $remoteIds[$remote->getPlatformStationId()] = true;
                if ($this->hasMatchingConsumingReservation($remote)) {
                    continue;
                }
                $existing = $this->byId($local, $remote->getPlatformStationId());
                if (null === $existing) {
                    $local[] = $remote;
                    continue;
                }
                $local = $this->replace(
                    $local,
                    $remote->withLocalConfiguration(
                        $existing->isActive(),
                        $existing->isDefault(),
                        $existing->getSort(),
                        $existing->getDropoffPointId(),
                    ),
                );
            }
            $reconciled = [];
            foreach ($local as $warehouse) {
                if (isset($remoteIds[$warehouse->getPlatformStationId()])) {
                    $reconciled[] = $warehouse;
                } elseif ($this->references->isReferenced($warehouse->getPlatformStationId())) {
                    // Keep frozen order sources resolvable, but never offer a missing source for new shipments.
                    $reconciled[] = $warehouse->withLocalConfiguration(
                        false,
                        false,
                        $warehouse->getSort(),
                        $warehouse->getDropoffPointId(),
                    );
                }
            }
            return $this->normalise($reconciled);
        });
    }

    /** @param callable(Warehouse[]): Warehouse[] $operation */
    private function mutate(callable $operation): void
    {
        $wpdb = $this->wpdb;
        $this->acquireLock();
        $transaction = false;
        try {
            $this->assertWrite($wpdb->query('START TRANSACTION'));
            $transaction = true;
            $before = $this->readAll();
            $after = $operation($before);
            $this->persist($after);
            $this->assertWrite($wpdb->query('COMMIT'));
        } catch (\Throwable $exception) {
            if ($transaction) {
                $wpdb->query('ROLLBACK');
            }
            throw $exception;
        } finally {
            $this->releaseLock();
        }
    }

    /** @param Warehouse[] $warehouses */
    private function persist(array $warehouses): void
    {
        $wpdb = $this->wpdb;
        $wanted = [];
        foreach ($warehouses as $warehouse) {
            $wanted[ $warehouse->getPlatformStationId() ] = true;
        }
        $existingRows = [];
        foreach ($this->readRows() as $existingRow) {
            $existingRows[ (string) $existingRow['station_id'] ] = $existingRow;
            if (! isset($wanted[ (string) $existingRow['station_id'] ])) {
                $this->assertWrite($wpdb->query($wpdb->prepare(
                    "DELETE FROM %i WHERE site_id = %s AND station_id = %s",
                    TableNames::validatedIdentifier($this->table),
                    $this->siteId,
                    (string) $existingRow['station_id'],
                )));
            }
        }
        $updatedAt = gmdate('Y-m-d H:i:s');
        foreach ($warehouses as $warehouse) {
            $existing = $existingRows[ $warehouse->getPlatformStationId() ] ?? null;
            $createdAt = is_array($existing)
                && ! empty($existing['created_at_utc'])
                ? (string) $existing['created_at_utc']
                : $updatedAt;
            $this->assertWrite($wpdb->replace($this->table, $this->row($warehouse, $createdAt, $updatedAt)));
        }
    }

    /** @return Warehouse[] */
    private function readAll(): array
    {
        return array_map(function (array $row): Warehouse {
            return $this->hydrate($row);
        }, $this->readRows());
    }

    /** @return array<int, array<string, mixed>> */
    private function readRows(): array
    {
        $wpdb = $this->wpdb;
        $output = defined('ARRAY_A') ? ARRAY_A : 'ARRAY_A';
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM %i WHERE site_id = %s ORDER BY sort_order ASC, station_id ASC",
            TableNames::validatedIdentifier($this->table),
            $this->siteId,
        ), $output);
        if (! is_array($rows)) {
            throw new RuntimeException('Could not read the warehouse catalog.');
        }
        return $rows;
    }

    /**
     * @param Warehouse[] $warehouses
     * @return Warehouse[]
     */
    private function normalise(array $warehouses): array
    {
        $active = array_values(array_filter($warehouses, static function (Warehouse $warehouse): bool {
            return $warehouse->isActive();
        }));
        if ([] === $active) {
            return array_map(static function (Warehouse $warehouse): Warehouse {
                return $warehouse->withLocalConfiguration(
                    false,
                    false,
                    $warehouse->getSort(),
                    $warehouse->getDropoffPointId(),
                );
            }, $warehouses);
        }
        $defaults = array_values(array_filter($active, static function (Warehouse $warehouse): bool {
            return $warehouse->isDefault();
        }));
        $default = 1 === count($defaults) ? $defaults[0] : $this->policy->promotion($active);
        return array_map(static function (Warehouse $warehouse) use ($default): Warehouse {
            return $warehouse->withLocalConfiguration(
                $warehouse->isActive(),
                $warehouse->isActive() && $warehouse->getPlatformStationId() === $default->getPlatformStationId(),
                $warehouse->getSort(),
                $warehouse->getDropoffPointId(),
            );
        }, $warehouses);
    }

    /**
     * @param Warehouse[] $warehouses
     * @return Warehouse[]
     */
    private function replace(array $warehouses, Warehouse $replacement): array
    {
        foreach ($warehouses as $key => $warehouse) {
            if ($warehouse->getPlatformStationId() === $replacement->getPlatformStationId()) {
                $warehouses[$key] = $replacement;
                return $warehouses;
            }
        } $warehouses[] = $replacement;
        return $warehouses;
    }
    /** @param Warehouse[] $warehouses */ private function byId(array $warehouses, string $stationId): ?Warehouse
    {
        foreach ($warehouses as $warehouse) {
            if ($warehouse->getPlatformStationId() === $stationId) {
                return $warehouse;
            }
        } return null;
    }
    /** @param Warehouse[] $warehouses */ private function required(array $warehouses, string $stationId): Warehouse
    {
        $warehouse = $this->byId($warehouses, $stationId);
        if (null === $warehouse) {
            throw new DomainException('Warehouse does not exist in this site catalog.');
        } return $warehouse;
    }
    /** @param Warehouse[] $warehouses */ private function hasNoActiveDefault(array $warehouses): bool
    {
        foreach ($warehouses as $warehouse) {
            if ($warehouse->isActive() && $warehouse->isDefault()) {
                return false;
            }
        } return true;
    }
    private function sameNullable(?string $left, ?string $right): bool
    {
        if (null === $left || null === $right) {
            return $left === $right;
        }
        return hash_equals($left, $right);
    }
    /** @param Warehouse[] $warehouses */ private function assertNewRowAllowed(
        array $warehouses,
        Warehouse $warehouse
    ): void {
        if (null !== $this->byId($warehouses, $warehouse->getPlatformStationId())) {
            return;
        }
        if ($this->hasMatchingConsumingReservation($warehouse)) {
            throw new DomainException('CONFLICT: reservation_required.');
        }
        if (count($warehouses) + $this->consumingReservationCount() >= self::MAX_WAREHOUSES) {
            throw new DomainException('A site can contain at most 20 warehouses.');
        }
    }

    private function assertDeletionAllowed(Warehouse $warehouse, bool $hasReplacement = false): void
    {
        if ($warehouse->isDefault() && ! $hasReplacement) {
            throw WarehouseManagementException::defaultDeleteForbidden();
        }
        if ($this->references->isReferenced($warehouse->getPlatformStationId())) {
            throw WarehouseManagementException::inUse();
        }
    }

    /** @return array<string, mixed> */ private function row(
        Warehouse $warehouse,
        string $createdAt,
        string $updatedAt
    ): array {
        return [
            'site_id' => $this->siteId,
            'station_id' => $warehouse->getPlatformStationId(),
            'name' => (string) $warehouse->getName(),
            'client_warehouse_id' => $warehouse->getClientWarehouseId(),
            'merchant_id' => $warehouse->getMerchantId(),
            'address_json' => $this->encode($warehouse->getAddress()),
            'geo_id' => null,
            'latitude' => null === $warehouse->getGeo() ? null : $warehouse->getGeo()['latitude'],
            'longitude' => null === $warehouse->getGeo() ? null : $warehouse->getGeo()['longitude'],
            'contact_json' => $this->encode($warehouse->getContact()),
            'active' => $warehouse->isActive() ? 1 : 0,
            'is_default' => $warehouse->isDefault() ? 1 : 0,
            'sort_order' => $warehouse->getSort(),
            'dropoff_point_id' => $warehouse->getDropoffPointId(),
            'provenance' => $warehouse->getProvenance(),
            'created_at_utc' => $createdAt,
            'updated_at_utc' => $updatedAt,
        ];
    }
    /** @param array<string,mixed> $row */ private function hydrate(array $row): Warehouse
    {
        $base = Warehouse::imported(
            (string) $row['station_id'],
            $this->nullable($row['client_warehouse_id'] ?? null),
            $this->nullable($row['merchant_id'] ?? null),
            (string) $row['name'],
            $this->decode($row['address_json'] ?? null),
            isset($row['latitude'], $row['longitude']) ? [
                'latitude' => (float) $row['latitude'],
                'longitude' => (float) $row['longitude'],
            ] : null,
            $this->decode($row['contact_json'] ?? null),
        );
        if (Warehouse::PROVENANCE_MANUAL === ($row['provenance'] ?? Warehouse::PROVENANCE_API)) {
            $base = Warehouse::manual((string) $row['station_id'], (string) $row['name']);
        }

        return $base->withLocalConfiguration(
            1 === (int) $row['active'],
            1 === (int) $row['is_default'],
            (int) $row['sort_order'],
            $this->nullable($row['dropoff_point_id'] ?? null),
        );
    }
    /** @param mixed $value */ private function encode($value): ?string
    {
        return null === $value ? null : json_encode($value, JSON_THROW_ON_ERROR);
    }
    /**
     * @param mixed $value
     * @return array<mixed>|null
     */
    private function decode($value): ?array
    {
        if (! is_string($value) || '' === $value) {
            return null;
        } $decoded = json_decode($value, true);
        return is_array($decoded) ? $decoded : null;
    }
    /** @param mixed $value */ private function nullable($value): ?string
    {
        return null === $value ? null : (string) $value;
    }
    /** @param mixed $result */ private function assertWrite($result): void
    {
        if (false === $result) {
            throw new RuntimeException('Could not persist the warehouse catalog.');
        }
    }
    private function acquireLock(): void
    {
        if (
            null === $this->lock
            || ! $this->lock->acquire('warehouse-catalog:' . $this->siteId, self::LOCK_TIMEOUT_SECONDS)
        ) {
            throw new RuntimeException('Could not lock the warehouse catalog.');
        }
    }
    private function releaseLock(): void
    {
        if (null !== $this->lock) {
            $this->lock->release('warehouse-catalog:' . $this->siteId);
        }
    }

    private function consumingReservationCount(): int
    {
        $count = 0;
        foreach ($this->reservationRows() as $row) {
            if (WarehouseProvisioningPhase::consumesCapacity((string) ($row['phase'] ?? ''))) {
                ++$count;
            }
        }
        return $count;
    }

    private function hasMatchingConsumingReservation(Warehouse $warehouse): bool
    {
        foreach ($this->reservationRows() as $row) {
            if (! WarehouseProvisioningPhase::consumesCapacity((string) ($row['phase'] ?? ''))) {
                continue;
            }
            if (
                WarehouseProvisioningMode::IMPORT === ($row['mode'] ?? null)
                && (string) ($row['station_id'] ?? '') === $warehouse->getPlatformStationId()
                && (empty($row['merchant_id']) || (string) $row['merchant_id'] === $warehouse->getMerchantId())
            ) {
                return true;
            }
            if (
                WarehouseProvisioningMode::CREATE === ($row['mode'] ?? null)
                && (string) ($row['merchant_id'] ?? '') === (string) $warehouse->getMerchantId()
                && (string) ($row['client_warehouse_id'] ?? '') === (string) $warehouse->getClientWarehouseId()
            ) {
                return true;
            }
        }
        return false;
    }

    /** @return array<int,array<string,mixed>> */
    private function reservationRows(): array
    {
        $wpdb = $this->wpdb;
        $output = defined('ARRAY_A') ? ARRAY_A : 'ARRAY_A';
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM %i WHERE site_id = %s",
            TableNames::validatedIdentifier($this->provisioningTable),
            $this->siteId,
        ), $output);
        if (! is_array($rows)) {
            throw new RuntimeException('Could not read warehouse provisioning reservations.');
        }
        return $rows;
    }
}
