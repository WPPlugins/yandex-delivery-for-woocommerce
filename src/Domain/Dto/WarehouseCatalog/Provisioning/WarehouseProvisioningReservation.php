<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Dto\WarehouseCatalog\Provisioning;

/** Durable, site-local capacity reservation. It is not a Warehouse. */
final class WarehouseProvisioningReservation
{
    /** @var string */ private $reservationId;
    /** @var WarehouseProvisioningRequest */ private $request;
    /** @var string */ private $ownerToken;
    /** @var string */ private $phase;
    /** @var string|null */ private $leaseExpiresAtUtc;
    /** @var string|null */ private $lastReconciledAtUtc;

    public function __construct(
        string $reservationId,
        WarehouseProvisioningRequest $request,
        string $ownerToken,
        string $phase,
        ?string $leaseExpiresAtUtc,
        ?string $lastReconciledAtUtc = null
    ) {
        $this->reservationId       = $reservationId;
        $this->request             = $request;
        $this->ownerToken          = $ownerToken;
        $this->phase               = $phase;
        $this->leaseExpiresAtUtc   = $leaseExpiresAtUtc;
        $this->lastReconciledAtUtc = $lastReconciledAtUtc;
    }

    public function reservationId(): string
    {
        return $this->reservationId;
    }
    public function request(): WarehouseProvisioningRequest
    {
        return $this->request;
    }
    public function ownerToken(): string
    {
        return $this->ownerToken;
    }
    public function phase(): string
    {
        return $this->phase;
    }
    public function leaseExpiresAtUtc(): ?string
    {
        return $this->leaseExpiresAtUtc;
    }
    public function lastReconciledAtUtc(): ?string
    {
        return $this->lastReconciledAtUtc;
    }
}
