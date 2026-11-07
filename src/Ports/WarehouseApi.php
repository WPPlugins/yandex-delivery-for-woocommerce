<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Ports;

use Yandex\Delivery\WooCommerce\Domain\Model\Warehouse;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\Warehouse\CreateWarehouseRequest;

interface WarehouseApi
{
    /** @return Warehouse[] */
    public function listWarehouses(?string $merchantId = null): array;

    /** Sends exactly one create request using the caller-owned stable client ID. */
    public function createWarehouse(CreateWarehouseRequest $request): Warehouse;

    /**
     * Resolves an ambiguous create outcome without issuing another create request.
     *
     * @return Warehouse|null The remote warehouse only when both IDs match.
     */
    public function reconcileWarehouseCreation(CreateWarehouseRequest $request): ?Warehouse;
}
