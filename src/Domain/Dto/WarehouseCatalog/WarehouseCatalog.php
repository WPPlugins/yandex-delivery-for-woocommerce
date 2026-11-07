<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Dto\WarehouseCatalog;

use Yandex\Delivery\WooCommerce\Domain\Model\Warehouse;

/** Immutable observable state of the site-local warehouse catalog. */
final class WarehouseCatalog
{
    public const ENABLED = 'ENABLED';
    public const DISABLED = 'DISABLED';
    public const EMPTY_DISABLED = 'EMPTY_DISABLED';

    /** @var Warehouse[] */
    private $warehouses;
    /** @var string */
    private $state;

    /** @param Warehouse[] $warehouses */
    public function __construct(array $warehouses, string $state)
    {
        $this->warehouses = array_values($warehouses);
        $this->state      = $state;
    }

    /** @return Warehouse[] */
    public function warehouses(): array
    {
        return $this->warehouses;
    }
    public function state(): string
    {
        return $this->state;
    }
}
