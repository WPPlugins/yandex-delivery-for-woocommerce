<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Shipment\Registry;

use InvalidArgumentException;

final class ShipmentRegistryPage
{
    /** @var ShipmentRegistryRow[] */ private $rows;
    /** @var int */ private $page;
    /** @var int */ private $pageSize;
    /** @var int */ private $totalItems;

    /** @param ShipmentRegistryRow[] $rows */
    public function __construct(array $rows, int $page, int $pageSize, int $totalItems)
    {
        foreach ($rows as $row) {
            if (! $row instanceof ShipmentRegistryRow) {
                throw new InvalidArgumentException('Shipment registry page row is invalid.');
            }
        }
        if (1 > $page || 1 > $pageSize || ShipmentRegistryFilters::MAX_PAGE_SIZE < $pageSize || 0 > $totalItems) {
            throw new InvalidArgumentException('Shipment registry page metadata is invalid.');
        }
        $this->rows = array_values($rows);
        $this->page = $page;
        $this->pageSize = $pageSize;
        $this->totalItems = $totalItems;
    }

    /** @return ShipmentRegistryRow[] */
    public function rows(): array
    {
        return $this->rows;
    }
    public function page(): int
    {
        return $this->page;
    }
    public function pageSize(): int
    {
        return $this->pageSize;
    }
    public function totalItems(): int
    {
        return $this->totalItems;
    }
    public function totalPages(): int
    {
        return 0 === $this->totalItems ? 0 : (int) ceil($this->totalItems / $this->pageSize);
    }
}
