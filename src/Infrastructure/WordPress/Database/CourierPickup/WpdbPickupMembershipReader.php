<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\CourierPickup;

use RuntimeException;
use Yandex\Delivery\WooCommerce\Application\CourierPickup\ReadModel\{
    PickupMembership,
    PickupMembershipReader,
};
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\TableNames;

/** Site/order/shipping-item lookup over immutable local pickup membership. */
final class WpdbPickupMembershipReader implements PickupMembershipReader
{
    /** @var \wpdb */ private $wpdb;
    /** @var TableNames */ private $tables;

    public function __construct(\wpdb $wpdb, TableNames $tables)
    {
        $this->wpdb = $wpdb;
        $this->tables = $tables;
    }

    public function find(string $siteId, int $orderId, int $shippingItemId): ?PickupMembership
    {
        $wpdb = $this->wpdb;
        if ('' === trim($siteId) || 191 < strlen($siteId) || 1 > $orderId || 1 > $shippingItemId) {
            throw new RuntimeException('Pickup membership lookup identity is invalid.');
        }
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT m.pickup_id, p.state
            FROM %i m
            INNER JOIN %i p
                ON p.id = m.pickup_id AND p.site_id = m.site_id
            WHERE m.site_id = %s AND m.order_id = %d AND m.shipping_item_id = %d
            ORDER BY m.id DESC
            LIMIT 1",
            [
                TableNames::validatedIdentifier($this->tables->courierPickupShipments()),
                TableNames::validatedIdentifier($this->tables->courierPickups()),
                $siteId,
                $orderId,
                $shippingItemId,
            ],
        ), ARRAY_A);
        if ('' !== (string) $wpdb->last_error) {
            throw new RuntimeException('Pickup membership lookup failed.');
        }
        if (null === $row) {
            return null;
        }
        if (! is_array($row) || ! isset($row['pickup_id'], $row['state'])) {
            throw new RuntimeException('Pickup membership lookup row is invalid.');
        }
        $pickupId = filter_var($row['pickup_id'], FILTER_VALIDATE_INT);
        if (false === $pickupId || 1 > $pickupId || ! is_string($row['state'])) {
            throw new RuntimeException('Pickup membership lookup row is invalid.');
        }

        return new PickupMembership($pickupId, $row['state']);
    }
}
