<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Warehouse\Registry;

use InvalidArgumentException;

final class WarehouseRegistryQueryParser
{
    /** @param array<string,mixed> $query */
    public function parse(array $query): WarehouseRegistryFilters
    {
        $status = $query['warehouse_status'] ?? 'active';
        if (! in_array($status, [ 'active', 'inactive' ], true)) {
            throw new InvalidArgumentException('Warehouse registry status query is invalid.');
        }
        return new WarehouseRegistryFilters(
            $this->integer($query, 'paged', 1),
            $this->integer($query, 'per_page', WarehouseRegistryFilters::DEFAULT_PAGE_SIZE),
            'active' === $status,
        );
    }

    /** @param array<string,mixed> $query */
    private function integer(array $query, string $key, int $default): int
    {
        if (! array_key_exists($key, $query) || '' === $query[ $key ]) {
            return $default;
        }
        $value = $query[ $key ];
        if (is_int($value) && 0 < $value) {
            return $value;
        }
        if (! is_string($value) || 1 !== preg_match('/^[1-9][0-9]*$/D', $value)) {
            throw new InvalidArgumentException('Warehouse registry integer query is invalid.');
        }

        return (int) $value;
    }
}
