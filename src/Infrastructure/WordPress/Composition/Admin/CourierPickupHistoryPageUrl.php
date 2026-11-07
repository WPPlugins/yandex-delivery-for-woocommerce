<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Composition\Admin;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Admin\Warehouse\CourierPickup\CourierPickupHistoryFilters;
use Yandex\Delivery\WooCommerce\Admin\Warehouse\CourierPickup\CourierPickupPageRenderer;
use Yandex\Delivery\WooCommerce\Security\SafeWebUrl;

final class CourierPickupHistoryPageUrl
{
    /** @var string */ private $adminUrl;

    public function __construct(string $adminUrl)
    {
        if (! SafeWebUrl::isSafe($adminUrl)) {
            throw new InvalidArgumentException('Courier pickup history admin URL is invalid.');
        }
        $this->adminUrl = $adminUrl;
    }

    public function __invoke(CourierPickupHistoryFilters $filters, int $page): string
    {
        if (1 > $page) {
            throw new InvalidArgumentException('Courier pickup history page is invalid.');
        }
        $query = [
            'page' => CourierPickupPageRenderer::PAGE_SLUG,
            'pickup_paged' => $page,
            'pickup_per_page' => $filters->pageSize(),
        ];
        if (null !== $filters->stationId()) {
            $query['pickup_station_id'] = $filters->stationId();
        }

        return $this->adminUrl . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }
}
