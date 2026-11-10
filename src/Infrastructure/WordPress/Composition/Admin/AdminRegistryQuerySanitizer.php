<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Composition\Admin;

/** Keeps only plain-text fields understood by each read-only admin screen. */
final class AdminRegistryQuerySanitizer
{
    /**
     * @param array<string,mixed> $query Already unslashed WordPress query.
     * @return array<string,string|false>
     */
    public static function shipments(array $query): array
    {
        return self::sanitize($query, [
            'paged',
            'per_page',
            'order_id',
            'request_id',
            'request_id_match',
            'shipment_state',
            'logistics_status',
            'logistics_status_match',
            'error_presence',
            'updated_from',
            'updated_to',
            'category',
            'ydwc_result',
            'ydwc_feedback',
        ]);
    }

    /**
     * @param array<string,mixed> $query Already unslashed WordPress query.
     * @return array<string,string|false>
     */
    public static function warehouses(array $query): array
    {
        return self::sanitize($query, ['paged', 'per_page', 'warehouse_status', 'ydwc_result']);
    }

    /**
     * @param array<string,mixed> $query Already unslashed WordPress query.
     * @return array<string,string|false>
     */
    public static function pickups(array $query): array
    {
        return self::sanitize($query, [
            'pickup_paged',
            'pickup_per_page',
            'pickup_station_id',
            'pickup_id',
        ]);
    }

    /**
     * @param array<string,mixed> $query
     * @param string[] $keys
     * @return array<string,string|false>
     */
    private static function sanitize(array $query, array $keys): array
    {
        $cleaned = [];
        foreach ($keys as $key) {
            if (! array_key_exists($key, $query)) {
                continue;
            }
            if (! is_string($query[$key])) {
                $cleaned[$key] = false;
                continue;
            }
            $value = sanitize_text_field($query[$key]);
            // Do not repair malformed IDs or filters into a different valid selection.
            // A false sentinel preserves the screen's existing invalid-input handling.
            $cleaned[$key] = $value === $query[$key] ? $value : false;
        }

        return $cleaned;
    }
}
