<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Warehouse\CourierPickup;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Domain\Model\CourierPickup;

final class CourierPickupHistoryPage
{
    /** @var CourierPickup[] */ private $pickups;
    /** @var int */ private $page;
    /** @var int */ private $pageSize;
    /** @var int */ private $totalItems;

    /** @param CourierPickup[] $pickups */
    public function __construct(array $pickups, int $page, int $pageSize, int $totalItems)
    {
        if (
            1 > $page
            || 1 > $pageSize
            || CourierPickupHistoryFilters::MAX_PAGE_SIZE < $pageSize
            || 0 > $totalItems
            || count($pickups) > $pageSize
        ) {
            throw new InvalidArgumentException('Courier pickup history page is invalid.');
        }
        foreach ($pickups as $pickup) {
            if (! $pickup instanceof CourierPickup) {
                throw new InvalidArgumentException('Courier pickup history contains an invalid row.');
            }
        }
        $this->pickups = array_values($pickups);
        $this->page = $page;
        $this->pageSize = $pageSize;
        $this->totalItems = $totalItems;
    }

    /** @return CourierPickup[] */
    public function pickups(): array
    {
        return $this->pickups;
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
