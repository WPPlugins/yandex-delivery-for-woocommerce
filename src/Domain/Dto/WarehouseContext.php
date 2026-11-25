<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Dto;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Domain\Model\Warehouse;

/**
 * The merchant origin used for pricing and shipment creation.
 *
 * This intentionally contains no WordPress persistence details. Consumers use
 * the effective platform station ID when building quotes and shipments: the
 * assigned merchant dropoff point, or the warehouse for courier collection.
 */
final class WarehouseContext
{
    /** @var string */
    private $platformStationId;
    /** @var string */
    private $provenance;
    /** @var string|null */
    private $name;

    private bool $standaloneDropoff = false;

    public function __construct(string $platformStationId, string $provenance, ?string $name = null)
    {
        if ('' === trim($platformStationId)) {
            throw new InvalidArgumentException('Warehouse platform station ID is required.');
        }
        if (! in_array($provenance, [ Warehouse::PROVENANCE_API, Warehouse::PROVENANCE_MANUAL ], true)) {
            throw new InvalidArgumentException('Warehouse provenance is invalid.');
        }

        $this->platformStationId = $platformStationId;
        $this->provenance        = $provenance;
        $this->name              = $name;
    }

    public static function standaloneDropoff(string $stationId): self
    {
        $source = new self($stationId, Warehouse::PROVENANCE_API);
        $source->standaloneDropoff = true;

        return $source;
    }

    public function isStandaloneDropoff(): bool
    {
        return $this->standaloneDropoff;
    }

    public static function fromWarehouse(Warehouse $warehouse, bool $courierCollection = false): self
    {
        return new self(
            $courierCollection
                ? $warehouse->getPlatformStationId()
                : ($warehouse->getDropoffPointId() ?? $warehouse->getPlatformStationId()),
            $warehouse->getProvenance(),
            $warehouse->getName(),
        );
    }

    public function getPlatformStationId(): string
    {
        return $this->platformStationId;
    }

    public function getProvenance(): string
    {
        return $this->provenance;
    }

    public function getName(): ?string
    {
        return $this->name;
    }
}
