<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Warehouse\CourierPickup;

use InvalidArgumentException;

/** Bounded server-side query for the current site's local pickup history. */
final class CourierPickupHistoryFilters
{
    public const DEFAULT_PAGE_SIZE = 50;
    public const MAX_PAGE_SIZE = 50;

    /** @var int */ private $page;
    /** @var int */ private $pageSize;
    /** @var string|null */ private $stationId;

    public function __construct(
        int $page = 1,
        int $pageSize = self::DEFAULT_PAGE_SIZE,
        ?string $stationId = null
    ) {
        if (
            1 > $page
            || 1 > $pageSize
            || self::MAX_PAGE_SIZE < $pageSize
            || $page > intdiv(PHP_INT_MAX, $pageSize)
            || (null !== $stationId && ('' === trim($stationId) || 191 < strlen($stationId)))
        ) {
            throw new InvalidArgumentException('Courier pickup history filters are invalid.');
        }
        $this->page = $page;
        $this->pageSize = $pageSize;
        $this->stationId = $stationId;
    }

    public function page(): int
    {
        return $this->page;
    }

    public function pageSize(): int
    {
        return $this->pageSize;
    }

    public function stationId(): ?string
    {
        return $this->stationId;
    }

    public function offset(): int
    {
        return ($this->page - 1) * $this->pageSize;
    }
}
