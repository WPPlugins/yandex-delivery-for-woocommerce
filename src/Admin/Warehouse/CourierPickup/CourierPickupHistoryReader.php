<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Warehouse\CourierPickup;

use Yandex\Delivery\WooCommerce\Ports\CourierPickupHistoryRepository;

/** Reads only durable rows created by this plugin; no provider list participates. */
final class CourierPickupHistoryReader
{
    /** @var CourierPickupHistoryRepository */ private $repository;

    public function __construct(CourierPickupHistoryRepository $repository)
    {
        $this->repository = $repository;
    }

    public function read(CourierPickupHistoryFilters $filters): CourierPickupHistoryPage
    {
        return new CourierPickupHistoryPage(
            $this->repository->listRecent(
                $filters->pageSize(),
                $filters->offset(),
                $filters->stationId(),
            ),
            $filters->page(),
            $filters->pageSize(),
            $this->repository->countRecent($filters->stationId()),
        );
    }
}
