<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Warehouse\Registry;

use InvalidArgumentException;

final class WarehouseRegistryPage
{
    /** @var WarehouseRegistryRow[] */ private $rows;
    /** @var int */ private $page;
    /** @var int */ private $pageSize;
    /** @var int */ private $totalItems;

    /** @param WarehouseRegistryRow[] $rows */
    public function __construct(array $rows, int $page, int $pageSize, int $totalItems)
    {
        if (1 > $page || 1 > $pageSize || WarehouseRegistryFilters::MAX_PAGE_SIZE < $pageSize || 0 > $totalItems) {
            throw new InvalidArgumentException('Warehouse registry page is invalid.');
        }
        foreach ($rows as $row) {
            if (! $row instanceof WarehouseRegistryRow) {
                throw new InvalidArgumentException('Warehouse registry page contains an invalid row.');
            }
        }
        if (count($rows) > $pageSize || count($rows) > $totalItems) {
            throw new InvalidArgumentException('Warehouse registry page is not bounded.');
        }
        $this->rows = array_values($rows);
        $this->page = $page;
        $this->pageSize = $pageSize;
        $this->totalItems = $totalItems;
    }

    /** @return WarehouseRegistryRow[] */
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
