<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Warehouse\CourierPickup;

use InvalidArgumentException;

final class CourierPickupHistoryQueryParser
{
    /** @param array<string,mixed> $query */
    public function parse(array $query): CourierPickupHistoryFilters
    {
        return new CourierPickupHistoryFilters(
            $this->integer($query, 'pickup_paged', 1),
            $this->integer($query, 'pickup_per_page', CourierPickupHistoryFilters::DEFAULT_PAGE_SIZE),
            $this->optionalStationId($query),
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
            throw new InvalidArgumentException('Courier pickup history integer query is invalid.');
        }

        return (int) $value;
    }

    /** @param array<string,mixed> $query */
    private function optionalStationId(array $query): ?string
    {
        if (! array_key_exists('pickup_station_id', $query) || '' === $query['pickup_station_id']) {
            return null;
        }
        if (! is_string($query['pickup_station_id'])) {
            throw new InvalidArgumentException('Courier pickup station filter is invalid.');
        }
        $stationId = trim($query['pickup_station_id']);
        if ('' === $stationId || 191 < strlen($stationId)) {
            throw new InvalidArgumentException('Courier pickup station filter is invalid.');
        }

        return $stationId;
    }
}
