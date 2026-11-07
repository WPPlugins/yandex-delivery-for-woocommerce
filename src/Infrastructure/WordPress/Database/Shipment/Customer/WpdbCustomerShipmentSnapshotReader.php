<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\Shipment\Customer;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Yandex\Delivery\WooCommerce\Customer\Delivery\{
    CustomerShipmentSnapshot,
    CustomerShipmentSnapshotReader,
};
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\TableNames;

/** One bounded, site-scoped read from plugin tables; it never touches Woo order storage. */
final class WpdbCustomerShipmentSnapshotReader implements CustomerShipmentSnapshotReader
{
    /** @var \wpdb */ private $wpdb;
    /** @var TableNames */ private $tables;
    /** @var string */ private $siteId;

    public function __construct(\wpdb $wpdb, TableNames $tables, string $siteId)
    {
        if ('' === trim($siteId) || 191 < strlen($siteId)) {
            throw new RuntimeException('Customer shipment reader site identity is invalid.');
        }
        $this->wpdb = $wpdb;
        $this->tables = $tables;
        $this->siteId = $siteId;
    }

    /**
     * @param array<int,int> $shippingItemIds
     * @return array<int,CustomerShipmentSnapshot>
     */
    public function findForOrder(int $orderId, array $shippingItemIds): array
    {
        $wpdb = $this->wpdb;
        $ids = array_values(array_unique(array_map('intval', $shippingItemIds)));
        if (1 > $orderId || [] === $ids || 3 < count($ids) || min($ids) < 1) {
            throw new RuntimeException('Customer shipment read bounds are invalid.');
        }
        $arguments = array_merge([ $this->siteId, $orderId ], $ids);
        $shipments = $this->tables->shipments();
        $polling = $this->tables->shipmentStatusPolling();
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT s.shipping_item_id, s.state, s.logistics_status, s.tracking_url,
                    s.updated_at_utc, p.tracking, p.status_history_json,
                    p.terminal_outcome, p.terminal, p.updated_at_utc AS polling_updated_at
                FROM " . '%i' . " s
                LEFT JOIN " . '%i' . " p
                    ON p.site_id = s.site_id
                    AND p.order_id = s.order_id
                    AND p.shipping_item_id = s.shipping_item_id
                WHERE s.site_id = %s AND s.order_id = %d
                    AND s.shipping_item_id IN (" . implode(',', array_fill(0, count($ids), '%d')) . ")
                ORDER BY s.shipping_item_id ASC",
            array_merge(
                [TableNames::validatedIdentifier($shipments), TableNames::validatedIdentifier($polling)],
                $arguments,
            ),
        ), ARRAY_A);
        if (! is_array($rows) || '' !== (string) $wpdb->last_error) {
            throw new RuntimeException('Customer shipment snapshots could not be loaded.');
        }
        $result = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                throw new RuntimeException('Customer shipment snapshot row is invalid.');
            }
            $itemId = isset($row['shipping_item_id']) ? (int) $row['shipping_item_id'] : 0;
            if (! in_array($itemId, $ids, true) || isset($result[ $itemId ])) {
                throw new RuntimeException('Customer shipment snapshot identity is invalid.');
            }
            $observed = $this->string($row, 'polling_updated_at') ?? $this->required($row, 'updated_at_utc');
            $result[ $itemId ] = new CustomerShipmentSnapshot(
                $this->required($row, 'state'),
                $this->string($row, 'logistics_status'),
                $this->string($row, 'tracking_url'),
                $this->string($row, 'tracking'),
                $this->string($row, 'terminal_outcome'),
                ! empty($row['terminal']),
                new DateTimeImmutable($observed, new DateTimeZone('UTC')),
                $this->history($row),
            );
        }

        return $result;
    }

    /** @param array<string,mixed> $row */
    private function required(array $row, string $key): string
    {
        $value = $this->string($row, $key);
        if (null === $value) {
            throw new RuntimeException('Customer shipment snapshot is incomplete.');
        }

        return $value;
    }

    /** @param array<string,mixed> $row */
    private function string(array $row, string $key): ?string
    {
        if (! isset($row[ $key ]) || '' === (string) $row[ $key ]) {
            return null;
        }

        return (string) $row[ $key ];
    }

    /**
     * @param array<string,mixed> $row
     * @return array<int,string>
     */
    private function history(array $row): array
    {
        $json = $this->string($row, 'status_history_json');
        if (null === $json) {
            return [];
        }
        $decoded = json_decode($json, true);
        if (! is_array($decoded) || array_values($decoded) !== $decoded || 50 < count($decoded)) {
            return [];
        }

        return array_values(array_filter($decoded, 'is_string'));
    }
}
