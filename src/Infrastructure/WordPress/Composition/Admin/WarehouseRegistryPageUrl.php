<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Composition\Admin;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Admin\Warehouse\Registry\WarehouseRegistryFilters;
use Yandex\Delivery\WooCommerce\Admin\Warehouse\Registry\WarehouseRegistryPageRenderer;
use Yandex\Delivery\WooCommerce\Security\SafeWebUrl;

final class WarehouseRegistryPageUrl
{
    /** @var string */ private $adminUrl;

    public function __construct(string $adminUrl)
    {
        if (! SafeWebUrl::isSafe($adminUrl)) {
            throw new InvalidArgumentException('Warehouse registry admin URL is invalid.');
        }
        $this->adminUrl = $adminUrl;
    }

    public function __invoke(WarehouseRegistryFilters $filters, int $page): string
    {
        return $this->adminUrl . '?' . http_build_query(
            [
                'page' => WarehouseRegistryPageRenderer::PAGE_SLUG,
                'paged' => $page,
                'per_page' => $filters->pageSize(),
                'warehouse_status' => $filters->active() ? 'active' : 'inactive',
            ],
            '',
            '&',
            PHP_QUERY_RFC3986,
        );
    }
}
