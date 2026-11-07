<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Warehouse\Registry;

use InvalidArgumentException;

final class WarehouseRegistryActionResult
{
    /** @var bool */ private $authorized;
    /** @var bool */ private $performed;
    /** @var string|null */ private $errorCode;
    /** @var WarehouseRegistryRow|null */ private $row;

    public function __construct(
        bool $authorized,
        bool $performed,
        ?string $errorCode,
        ?WarehouseRegistryRow $row
    ) {
        if (
            ! in_array(
                $errorCode,
                [
                    null,
                    'forbidden',
                    'invalid_request',
                    'warehouse_not_found',
                    'station_id_mismatch',
                    'default_delete_forbidden',
                    'default_replacement_required',
                    'warehouse_in_use',
                    'warehouse_conflict',
                    'warehouse_request_failed',
                    'readback_failed',
                    'dropoff_unassigned',
                    'dropoff_ready',
                    'dropoff_stale_reset',
                    'dropoff_temporary_failure',
                ],
                true,
            )
        ) {
            throw new InvalidArgumentException('Warehouse registry action error is invalid.');
        }
        if (! $authorized && ($performed || 'forbidden' !== $errorCode || null !== $row)) {
            throw new InvalidArgumentException('Denied warehouse registry action is invalid.');
        }
        $this->authorized = $authorized;
        $this->performed = $performed;
        $this->errorCode = $errorCode;
        $this->row = $row;
    }

    public function isAuthorized(): bool
    {
        return $this->authorized;
    }
    public function wasPerformed(): bool
    {
        return $this->performed;
    }
    public function errorCode(): ?string
    {
        return $this->errorCode;
    }
    public function row(): ?WarehouseRegistryRow
    {
        return $this->row;
    }
}
