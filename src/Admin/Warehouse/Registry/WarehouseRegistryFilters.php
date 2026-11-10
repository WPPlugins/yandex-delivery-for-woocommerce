<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Warehouse\Registry;

use InvalidArgumentException;

/** Bounded server-side pagination contract for the site warehouse catalog. */
final class WarehouseRegistryFilters
{
    public const DEFAULT_PAGE_SIZE = 50;
    public const MAX_PAGE_SIZE = 50;

    /** @var int */ private $page;
    /** @var int */ private $pageSize;
    /** @var bool */ private $active;

    public function __construct(int $page = 1, int $pageSize = self::DEFAULT_PAGE_SIZE, bool $active = true)
    {
        if (1 > $page || 1 > $pageSize || self::MAX_PAGE_SIZE < $pageSize) {
            throw new InvalidArgumentException('Warehouse registry pagination is invalid.');
        }
        $this->page = $page;
        $this->pageSize = $pageSize;
        $this->active = $active;
    }

    public function page(): int
    {
        return $this->page;
    }

    public function pageSize(): int
    {
        return $this->pageSize;
    }

    public function active(): bool
    {
        return $this->active;
    }
}
