<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Warehouse\Sync;

use Yandex\Delivery\WooCommerce\Domain\Model\Warehouse;

/**
 * The outcome of a remote warehouse reconciliation.
 *
 * Existing local selections are intentionally reported instead of replaced:
 * the repository boundary only owns default selection, while local warehouse
 * configuration is owned by subsequent warehouse workflows.
 */
final class WarehouseSyncResult
{
    /** @var Warehouse[] */
    private array $remoteWarehouses;

    private ?Warehouse $importedWarehouse;

    private ?Warehouse $updatedWarehouse;

    private ?Warehouse $missingRemoteWarehouse;

    private ?Warehouse $preservedDefault;

    /**
     * @param Warehouse[] $remoteWarehouses
     */
    public function __construct(
        array $remoteWarehouses,
        ?Warehouse $importedWarehouse,
        ?Warehouse $updatedWarehouse,
        ?Warehouse $missingRemoteWarehouse,
        ?Warehouse $preservedDefault
    ) {
        $this->remoteWarehouses       = $remoteWarehouses;
        $this->importedWarehouse      = $importedWarehouse;
        $this->updatedWarehouse       = $updatedWarehouse;
        $this->missingRemoteWarehouse = $missingRemoteWarehouse;
        $this->preservedDefault       = $preservedDefault;
    }

    /** @return Warehouse[] */
    public function remoteWarehouses(): array
    {
        return $this->remoteWarehouses;
    }

    public function importedWarehouse(): ?Warehouse
    {
        return $this->importedWarehouse;
    }

    public function updatedWarehouse(): ?Warehouse
    {
        return $this->updatedWarehouse;
    }

    public function missingRemoteWarehouse(): ?Warehouse
    {
        return $this->missingRemoteWarehouse;
    }

    public function preservedDefault(): ?Warehouse
    {
        return $this->preservedDefault;
    }

    public function imported(): bool
    {
        return null !== $this->importedWarehouse;
    }

    public function hasRemoteUpdate(): bool
    {
        return null !== $this->updatedWarehouse;
    }

    public function hasMissingRemoteWarehouse(): bool
    {
        return null !== $this->missingRemoteWarehouse;
    }
}
