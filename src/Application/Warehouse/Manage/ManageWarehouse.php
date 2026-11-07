<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Warehouse\Manage;

use Yandex\Delivery\WooCommerce\Admin\Warehouse\Form\WarehouseForm;
use Yandex\Delivery\WooCommerce\Domain\Model\Warehouse;
use Yandex\Delivery\WooCommerce\Ports\WarehouseRepository;

/** Manager-facing boundary for local-only warehouse lifecycle operations. */
final class ManageWarehouse
{
    /** @var WarehouseRepository */
    private $warehouses;
    public function __construct(WarehouseRepository $warehouses)
    {
        $this->warehouses = $warehouses;
    }

    public function update(string $stationId, WarehouseForm $form): Warehouse
    {
        if (! hash_equals($stationId, $form->getPlatformStationId())) {
            throw WarehouseManagementException::stationIdMismatch();
        }
        $existing = $this->warehouses->find($stationId);
        if (null === $existing) {
            throw WarehouseManagementException::notFound();
        }
        if ($existing->isActive() && $existing->isDefault() && ! $form->isActive()) {
            throw WarehouseManagementException::defaultReplacementRequired();
        }

        $updated = $this->warehouses->update($stationId, $existing->withLocalConfiguration(
            $form->isActive(),
            $form->isDefault(),
            $form->getSort(),
            $form->getDropoffPointId(),
            Warehouse::PROVENANCE_MANUAL === $existing->getProvenance() ? $form->getName() : null,
            Warehouse::PROVENANCE_MANUAL === $existing->getProvenance() ? $form->getAddress() : null,
            Warehouse::PROVENANCE_MANUAL === $existing->getProvenance() ? $form->getGeo() : null,
            Warehouse::PROVENANCE_MANUAL === $existing->getProvenance() ? $form->getContact() : null,
        ));
        if ($form->isDefault() && $updated->isActive()) {
            return $this->warehouses->setDefault($stationId);
        }

        return $updated;
    }

    public function setDefault(string $stationId): Warehouse
    {
        if (null === $this->warehouses->find($stationId)) {
            throw WarehouseManagementException::notFound();
        }

        return $this->warehouses->setDefault($stationId);
    }

    public function activate(string $stationId): Warehouse
    {
        $warehouse = $this->warehouses->find($stationId);
        if (null === $warehouse) {
            throw WarehouseManagementException::notFound();
        }
        if ($warehouse->isActive()) {
            return $warehouse;
        }

        return $this->warehouses->update(
            $stationId,
            $warehouse->withLocalConfiguration(
                true,
                $warehouse->isDefault(),
                $warehouse->getSort(),
                $warehouse->getDropoffPointId(),
            ),
        );
    }

    public function deactivate(string $stationId, ?string $replacementStationId = null): Warehouse
    {
        $warehouse = $this->warehouses->find($stationId);
        if (null === $warehouse) {
            throw WarehouseManagementException::notFound();
        }
        if (! $warehouse->isActive()) {
            return $warehouse;
        }
        if ($warehouse->isDefault() && null === $replacementStationId) {
            throw WarehouseManagementException::defaultReplacementRequired();
        }

        $this->warehouses->deactivate($stationId, $replacementStationId);
        $updated = $this->warehouses->find($stationId);
        if (null === $updated) {
            throw WarehouseManagementException::notFound();
        }

        return $updated;
    }

    public function delete(string $stationId, ?string $replacementStationId = null): void
    {
        $warehouse = $this->warehouses->find($stationId);
        if (null === $warehouse) {
            throw WarehouseManagementException::notFound();
        }
        if ($warehouse->isDefault() && null === $replacementStationId) {
            throw WarehouseManagementException::defaultReplacementRequired();
        }

        if (1 === $this->warehouses->count()) {
            $this->warehouses->deleteLastAndDisable($stationId);
            return;
        }
        $this->warehouses->delete($stationId, $replacementStationId);
    }
}
