<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Dto\WarehouseCatalog\Provisioning;

use InvalidArgumentException;

/** Canonical, non-secret identity for a single create or import operation. */
final class WarehouseProvisioningIdentity
{
    /** @var string */ private $mode;
    /** @var string|null */ private $merchantId;
    /** @var string|null */ private $clientWarehouseId;
    /** @var string|null */ private $stationId;

    private function __construct(string $mode, ?string $merchantId, ?string $clientWarehouseId, ?string $stationId)
    {
        $this->mode              = $mode;
        $merchantId = null === $merchantId ? '' : trim($merchantId);
        $this->merchantId        = '' === $merchantId ? null : $merchantId;
        $this->clientWarehouseId = $clientWarehouseId;
        $this->stationId         = $stationId;
    }

    public static function create(?string $merchantId, string $clientWarehouseId): self
    {
        if ('' === $clientWarehouseId) {
            throw new InvalidArgumentException('Create identity requires client_warehouse_id.');
        }
        return new self(WarehouseProvisioningMode::CREATE, $merchantId, $clientWarehouseId, null);
    }

    public static function import(string $stationId, ?string $merchantId = null): self
    {
        if ('' === $stationId) {
            throw new InvalidArgumentException('Import identity requires station_id.');
        }
        return new self(WarehouseProvisioningMode::IMPORT, $merchantId, null, $stationId);
    }

    public function mode(): string
    {
        return $this->mode;
    }
    public function merchantId(): ?string
    {
        return $this->merchantId;
    }
    public function clientWarehouseId(): ?string
    {
        return $this->clientWarehouseId;
    }
    public function stationId(): ?string
    {
        return $this->stationId;
    }
    public function operationKey(): string
    {
        return hash('sha256', json_encode($this->canonical(), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /** @return array<string,string|null> */
    public function canonical(): array
    {
        return [
            'mode' => $this->mode,
            'merchant_id' => $this->merchantId,
            'client_warehouse_id' => $this->clientWarehouseId,
            'station_id' => $this->stationId,
        ];
    }
}
