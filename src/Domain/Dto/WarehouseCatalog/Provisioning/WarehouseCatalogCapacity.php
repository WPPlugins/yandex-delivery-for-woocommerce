<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Dto\WarehouseCatalog\Provisioning;

/** Immutable capacity view; reservations never appear in the warehouse catalog. */
final class WarehouseCatalogCapacity
{
    /** @var int */ private $configuredRows;
    /** @var int */ private $consumingReservations;

    public function __construct(int $configuredRows, int $consumingReservations)
    {
        $this->configuredRows        = $configuredRows;
        $this->consumingReservations = $consumingReservations;
    }

    public function configuredRows(): int
    {
        return $this->configuredRows;
    }
    public function consumingReservations(): int
    {
        return $this->consumingReservations;
    }
    public function total(): int
    {
        return $this->configuredRows + $this->consumingReservations;
    }
    public function remaining(int $maximum): int
    {
        return max(0, $maximum - $this->total());
    }
}
