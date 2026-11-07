<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\Warehouse;

use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\TableNames;
use RuntimeException;
use Yandex\Delivery\WooCommerce\Application\Warehouse\Manage\WarehouseReferenceLookup;
use Yandex\Delivery\WooCommerce\Module\Checkout\PreparedEvidence;

/** Site-local reference evidence from shipment tables and WooCommerce order CRUD. */
final class WordPressWarehouseReferenceLookup implements WarehouseReferenceLookup
{
    private const ORDER_BATCH_SIZE = 100;

    /** @var \wpdb */
    private $wpdb;
    /** @var string */
    private $siteId;
    /** @var string */
    private $shipmentsTable;
    /** @var string */
    private $shipmentInputsTable;
    /** @var callable */
    private $orderBatchLoader;

    /**
     * @param \wpdb $wpdb WordPress wpdb-compatible connection.
     * @param callable(int,int): array<int,object>|null $orderBatchLoader
     */
    public function __construct(
        $wpdb,
        string $siteId,
        ?string $shipmentsTable = null,
        ?string $shipmentInputsTable = null,
        ?callable $orderBatchLoader = null
    ) {
        $this->wpdb = $wpdb;
        $this->siteId = $siteId;
        $this->shipmentsTable = $shipmentsTable ?? $wpdb->prefix . 'ydwc_shipments';
        $this->shipmentInputsTable = $shipmentInputsTable ?? $wpdb->prefix . 'ydwc_shipment_inputs';
        $this->orderBatchLoader = $orderBatchLoader ?? static function (int $page, int $limit): array {
            if (! function_exists('wc_get_orders')) {
                return [];
            }
            $orders = wc_get_orders([
                'limit' => $limit,
                'paged' => $page,
                'return' => 'objects',
                'orderby' => 'ID',
                'order' => 'ASC',
            ]);
            if (! is_array($orders)) {
                throw new RuntimeException('Could not inspect WooCommerce warehouse references.');
            }
            return $orders;
        };
    }

    public function isReferenced(string $stationId): bool
    {
        if ('' === trim($stationId)) {
            throw new RuntimeException('Warehouse reference lookup requires station_id.');
        }
        if ($this->hasShipmentReference($stationId) || $this->hasPreparedOrderReference($stationId)) {
            return true;
        }

        return $this->hasWooCommerceOrderReference($stationId);
    }

    private function hasShipmentReference(string $stationId): bool
    {
        $wpdb = $this->wpdb;
        $found = $wpdb->get_var($wpdb->prepare(
            "SELECT 1 FROM %i WHERE site_id = %s AND warehouse_station_id = %s LIMIT 1",
            TableNames::validatedIdentifier($this->shipmentsTable),
            $this->siteId,
            $stationId,
        ));
        $this->assertDatabase();
        return null !== $found;
    }

    private function hasPreparedOrderReference(string $stationId): bool
    {
        $wpdb = $this->wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT payload_json, payload_sha256 FROM %i WHERE site_id = %s",
            TableNames::validatedIdentifier($this->shipmentInputsTable),
            $this->siteId,
        ), defined('ARRAY_A') ? ARRAY_A : 'ARRAY_A');
        $this->assertDatabase();
        if (! is_array($rows)) {
            throw new RuntimeException('Could not inspect prepared order warehouse references.');
        }
        foreach ($rows as $row) {
            if (! is_array($row) || ! isset($row['payload_json'], $row['payload_sha256'])) {
                throw new RuntimeException('Prepared order warehouse evidence is malformed.');
            }
            $json = (string) $row['payload_json'];
            $hash = (string) $row['payload_sha256'];
            $payload = $this->evidencePayload($json, $hash, 'Prepared order warehouse evidence is malformed.');
            if (hash_equals($stationId, $payload['source'])) {
                return true;
            }
        }
        return false;
    }

    private function hasWooCommerceOrderReference(string $stationId): bool
    {
        for ($page = 1;; ++$page) {
            $orders = call_user_func($this->orderBatchLoader, $page, self::ORDER_BATCH_SIZE);
            if (! is_array($orders)) {
                throw new RuntimeException('Could not inspect WooCommerce warehouse references.');
            }
            foreach ($orders as $order) {
                if (! is_object($order) || ! method_exists($order, 'get_items')) {
                    throw new RuntimeException('WooCommerce warehouse reference is malformed.');
                }
                foreach ($order->get_items('shipping') as $item) {
                    if ($this->shippingItemReferences($item, $stationId)) {
                        return true;
                    }
                }
            }
            if (count($orders) < self::ORDER_BATCH_SIZE) {
                return false;
            }
        }
    }

    /** @param mixed $item */
    private function shippingItemReferences($item, string $stationId): bool
    {
        if (! is_object($item) || ! method_exists($item, 'get_meta')) {
            throw new RuntimeException('WooCommerce shipping item is malformed.');
        }
        $json = (string) $item->get_meta('_ydwc_prepared_evidence_v1', true);
        if ('' === $json) {
            return false;
        }
        $hash = (string) $item->get_meta('_ydwc_prepared_evidence_sha256', true);
        $payload = $this->evidencePayload($json, $hash, 'WooCommerce warehouse evidence is malformed.');
        return hash_equals($stationId, $payload['source']);
    }

    /** @return array<string, mixed> */
    private function evidencePayload(string $json, string $hash, string $errorMessage): array
    {
        try {
            return PreparedEvidence::fromCanonical($json, $hash)->payload();
        } catch (\Throwable $exception) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal fixed messages and exception chaining are not output.
            throw new RuntimeException($errorMessage, 0, $exception);
        }
    }

    private function assertDatabase(): void
    {
        if ('' !== (string) $this->wpdb->last_error) {
            throw new RuntimeException('Could not inspect warehouse references.');
        }
    }
}
