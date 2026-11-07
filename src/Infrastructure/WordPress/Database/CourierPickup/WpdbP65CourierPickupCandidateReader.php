<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\CourierPickup;

// phpcs:disable Generic.Files.LineLength.TooLong -- Join predicates mirror compound site/shipment indexes.

use RuntimeException;
use Yandex\Delivery\WooCommerce\Application\CourierPickup\Selection\PickupCandidateRecord;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\ShipmentKey;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\TableNames;
use Yandex\Delivery\WooCommerce\Ports\P65CourierPickupCandidateReader;

/** Bounded site-local projection; application code remains the eligibility authority. */
final class WpdbP65CourierPickupCandidateReader implements P65CourierPickupCandidateReader
{
    /** @var \wpdb */ private $wpdb;
    /** @var string */ private $shipments;
    /** @var string */ private $polling;
    /** @var string */ private $cancellations;
    /** @var string */ private $members;

    /** @param \wpdb $wpdb */
    public function __construct($wpdb, TableNames $tables)
    {
        $this->wpdb = $wpdb;
        $this->shipments = $tables->shipments();
        $this->polling = $tables->shipmentStatusPolling();
        $this->cancellations = $tables->shipmentCancellations();
        $this->members = $tables->courierPickupShipments();
    }

    public function listForSite(string $siteId, int $limit): array
    {
        if ('' === trim($siteId) || 1 > $limit || 50 < $limit) {
            throw new \InvalidArgumentException('Pickup candidate query is invalid.');
        }
        // Revalidate identifiers before binding them at the query boundary.
        $wpdb = $this->wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT s.id AS shipment_id, s.site_id, s.order_id, s.shipping_item_id, s.state AS shipment_state, s.request_id AS provider_request_id, s.operator_request_id, s.warehouse_station_id AS station_id, p.id AS polling_present, p.status_history_json, p.terminal AS polling_terminal, c.id AS cancellation_id, m.id AS active_membership_id FROM %i s LEFT JOIN %i p ON p.site_id = s.site_id AND p.order_id = s.order_id AND p.shipping_item_id = s.shipping_item_id LEFT JOIN %i c ON c.site_id = s.site_id AND c.order_id = s.order_id AND c.shipping_item_id = s.shipping_item_id LEFT JOIN %i m ON m.site_id = s.site_id AND m.shipment_id = s.id AND m.active_shipment_id = s.id WHERE s.site_id = %s AND s.state = 'CONFIRMED' AND s.request_id IS NOT NULL AND s.request_id <> '' AND s.operator_request_id IS NOT NULL AND s.operator_request_id <> '' AND s.warehouse_station_id IS NOT NULL AND s.warehouse_station_id <> '' ORDER BY s.id ASC LIMIT %d",
            TableNames::validatedIdentifier($this->shipments),
            TableNames::validatedIdentifier($this->polling),
            TableNames::validatedIdentifier($this->cancellations),
            TableNames::validatedIdentifier($this->members),
            $siteId,
            $limit,
        ), ARRAY_A);
        if (! is_array($rows)) {
            throw new RuntimeException('Could not load courier pickup candidates.');
        }

        return array_map(static function ($row): PickupCandidateRecord {
            if (! is_array($row)) {
                throw new RuntimeException('Courier pickup candidate row is invalid.');
            }
            return new PickupCandidateRecord($row);
        }, $rows);
    }

    public function findForSite(string $siteId, string $shipmentKey): ?PickupCandidateRecord
    {
        try {
            $key = ShipmentKey::fromKey($shipmentKey);
        } catch (\InvalidArgumentException $exception) {
            return null;
        }
        if (! hash_equals($siteId, $key->getSiteId())) {
            return null;
        }
        $wpdb = $this->wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT s.id AS shipment_id, s.site_id, s.order_id, s.shipping_item_id, s.state AS shipment_state, s.request_id AS provider_request_id, s.operator_request_id, s.warehouse_station_id AS station_id, p.id AS polling_present, p.status_history_json, p.terminal AS polling_terminal, c.id AS cancellation_id, m.id AS active_membership_id FROM %i s LEFT JOIN %i p ON p.site_id = s.site_id AND p.order_id = s.order_id AND p.shipping_item_id = s.shipping_item_id LEFT JOIN %i c ON c.site_id = s.site_id AND c.order_id = s.order_id AND c.shipping_item_id = s.shipping_item_id LEFT JOIN %i m ON m.site_id = s.site_id AND m.shipment_id = s.id AND m.active_shipment_id = s.id WHERE s.site_id = %s AND s.order_id = %d AND s.shipping_item_id = %d LIMIT 1",
            TableNames::validatedIdentifier($this->shipments),
            TableNames::validatedIdentifier($this->polling),
            TableNames::validatedIdentifier($this->cancellations),
            TableNames::validatedIdentifier($this->members),
            $siteId,
            $key->getOrderId(),
            $key->getShippingItemId(),
        ), ARRAY_A);

        return is_array($row) ? new PickupCandidateRecord($row) : null;
    }
}
