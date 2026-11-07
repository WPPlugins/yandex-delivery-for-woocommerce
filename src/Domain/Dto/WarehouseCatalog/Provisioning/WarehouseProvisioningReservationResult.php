<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Dto\WarehouseCatalog\Provisioning;

final class WarehouseProvisioningReservationResult
{
    /** @var string */ private $outcome;
    /** @var WarehouseProvisioningReservation|null */ private $reservation;
    /** @var WarehouseCatalogCapacity|null */ private $capacity;

    public function __construct(
        string $outcome,
        ?WarehouseProvisioningReservation $reservation = null,
        ?WarehouseCatalogCapacity $capacity = null
    ) {
        $this->outcome     = $outcome;
        $this->reservation = $reservation;
        $this->capacity    = $capacity;
    }
    public function outcome(): string
    {
        return $this->outcome;
    }
    public function reservation(): ?WarehouseProvisioningReservation
    {
        return $this->reservation;
    }
    public function capacity(): ?WarehouseCatalogCapacity
    {
        return $this->capacity;
    }
}
