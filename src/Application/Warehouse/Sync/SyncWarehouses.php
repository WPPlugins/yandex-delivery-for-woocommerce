<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Warehouse\Sync;

use Yandex\Delivery\WooCommerce\Domain\Model\Warehouse;
use Yandex\Delivery\WooCommerce\Ports\WarehouseApi;
use Yandex\Delivery\WooCommerce\Ports\WarehouseRepository;

/**
 * Reconciles the complete remote catalog, reporting changes to the previous default.
 * Filtering by merchant is deliberately unavailable: a partial list cannot prove deletion.
 */
final class SyncWarehouses
{
    private WarehouseApi $api;

    private WarehouseRepository $repository;

    /** @var callable(Warehouse, Warehouse): bool */
    private $sameWarehouse;

    /**
     * @param callable(Warehouse, Warehouse): bool|null $sameWarehouse
     */
    public function __construct(WarehouseApi $api, WarehouseRepository $repository, ?callable $sameWarehouse = null)
    {
        $this->api             = $api;
        $this->repository      = $repository;
        $this->sameWarehouse   = $sameWarehouse ?? static function (Warehouse $left, Warehouse $right): bool {
            return $left === $right;
        };
    }

    public function sync(): WarehouseSyncResult
    {
        $remoteWarehouses = $this->api->listWarehouses();
        $localDefault     = $this->repository->findDefault();
        $matchingRemote   = null;

        foreach ($remoteWarehouses as $remoteWarehouse) {
            if (null !== $localDefault && ($this->sameWarehouse)($localDefault, $remoteWarehouse)) {
                $matchingRemote = $remoteWarehouse;
                break;
            }
        }

        $this->repository->synchronize($remoteWarehouses);
        $preservedDefault = $this->repository->findDefault();
        if (null === $localDefault) {
            return new WarehouseSyncResult(
                $remoteWarehouses,
                $remoteWarehouses[0] ?? null,
                null,
                null,
                $preservedDefault,
            );
        }

        if (null !== $matchingRemote) {
            return new WarehouseSyncResult($remoteWarehouses, null, $matchingRemote, null, $preservedDefault);
        }

        return new WarehouseSyncResult($remoteWarehouses, null, null, $localDefault, $preservedDefault);
    }
}
