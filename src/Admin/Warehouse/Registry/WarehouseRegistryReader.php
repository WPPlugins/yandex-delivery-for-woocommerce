<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Warehouse\Registry;

use RuntimeException;
use Yandex\Delivery\WooCommerce\Domain\Model\Warehouse;
use Yandex\Delivery\WooCommerce\Ports\WarehouseRepository;

/** Site scope is owned by the injected canonical WarehouseRepository instance. */
final class WarehouseRegistryReader
{
    /** @var WarehouseRepository */ private $warehouses;

    public function __construct(WarehouseRepository $warehouses)
    {
        $this->warehouses = $warehouses;
    }

    public function read(WarehouseRegistryFilters $filters): WarehouseRegistryPage
    {
        $warehouses = $this->orderedWarehouses();
        $matching = array_values(array_filter($warehouses, static function (Warehouse $warehouse) use ($filters): bool {
            return $warehouse->isActive() === $filters->active();
        }));
        $offset = ($filters->page() - 1) * $filters->pageSize();
        $rows = [];
        foreach (array_slice($matching, $offset, $filters->pageSize()) as $warehouse) {
            $rows[] = $this->row($warehouse, $warehouses);
        }

        return new WarehouseRegistryPage(
            $rows,
            $filters->page(),
            $filters->pageSize(),
            count($matching),
        );
    }

    public function find(string $stationId): ?WarehouseRegistryRow
    {
        $warehouses = $this->orderedWarehouses();
        foreach ($warehouses as $warehouse) {
            if (hash_equals($warehouse->getPlatformStationId(), $stationId)) {
                return $this->row($warehouse, $warehouses);
            }
        }

        return null;
    }

    /** @return Warehouse[] */
    private function orderedWarehouses(): array
    {
        $warehouses = $this->warehouses->list();
        $indexed = [];
        $active = [];
        $defaultCount = 0;
        foreach ($warehouses as $warehouse) {
            if (! $warehouse instanceof Warehouse) {
                throw new RuntimeException('Warehouse registry source returned an invalid row.');
            }
            $stationId = $warehouse->getPlatformStationId();
            if (isset($indexed[ $stationId ])) {
                throw new RuntimeException('Warehouse registry source contains a duplicate station.');
            }
            $indexed[ $stationId ] = $warehouse;
            if ($warehouse->isActive()) {
                $active[] = $stationId;
                if ($warehouse->isDefault()) {
                    ++$defaultCount;
                }
            } elseif ($warehouse->isDefault()) {
                throw new RuntimeException('An inactive warehouse cannot be default.');
            }
        }
        if ([] !== $active && 1 !== $defaultCount) {
            throw new RuntimeException('Exactly one active warehouse must be default.');
        }
        if ([] === $active && 0 !== $defaultCount) {
            throw new RuntimeException('A disabled warehouse catalog cannot have a default.');
        }
        uasort($indexed, static function (Warehouse $left, Warehouse $right): int {
            if ($left->isDefault() !== $right->isDefault()) {
                return $right->isDefault() <=> $left->isDefault();
            }
            if ($left->getSort() !== $right->getSort()) {
                return $left->getSort() <=> $right->getSort();
            }

            return strcmp($left->getPlatformStationId(), $right->getPlatformStationId());
        });

        return array_values($indexed);
    }

    /** @param Warehouse[] $warehouses */
    private function row(Warehouse $warehouse, array $warehouses): WarehouseRegistryRow
    {
        $replacements = [];
        // Only the single default warehouse needs a replacement when it is disabled or deleted.
        if ($warehouse->isDefault()) {
            foreach ($warehouses as $candidate) {
                if (
                    ! $candidate->isActive()
                    || hash_equals($warehouse->getPlatformStationId(), $candidate->getPlatformStationId())
                ) {
                    continue;
                }
                $replacements[] = [
                    'station_id' => $candidate->getPlatformStationId(),
                    'name' => (string) $candidate->getName(),
                ];
            }
        }

        return new WarehouseRegistryRow(
            $warehouse->getPlatformStationId(),
            (string) $warehouse->getName(),
            $warehouse->isActive(),
            $warehouse->isDefault(),
            $warehouse->getSort(),
            $warehouse->getProvenance(),
            $warehouse->getDropoffPointId(),
            $replacements,
        );
    }
}
