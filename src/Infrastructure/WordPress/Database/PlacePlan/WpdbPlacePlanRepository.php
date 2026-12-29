<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\PlacePlan;

use RuntimeException;
use UnexpectedValueException;
use Yandex\Delivery\WooCommerce\Checkout\Package\Mapping\MappedPackage;
use Yandex\Delivery\WooCommerce\Domain\Model\PlacePlan;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\ShipmentKey;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\TableNames;
use Yandex\Delivery\WooCommerce\Ports\PlacePlanRepository;

/**
 * WordPress persistence for a shipment's manual place-plan override.
 */
final class WpdbPlacePlanRepository implements PlacePlanRepository
{
    /** @var \wpdb */
    private $wpdb;

    /** @var string */
    private $table;

    /** @var PlacePlanRecordCodec */
    private $codec;

    public function __construct(\wpdb $wpdb, string $table, ?PlacePlanRecordCodec $codec = null)
    {
        $this->wpdb  = $wpdb;
        $this->table = TableNames::validatedIdentifier($table);
        $this->codec = $codec ?: new PlacePlanRecordCodec();
    }

    public function find(ShipmentKey $shipmentKey, MappedPackage $package): ?PlacePlan
    {
        $wpdb = $this->wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT plan_json FROM %i WHERE site_id = %s AND order_id = %d AND shipping_item_id = %d",
            TableNames::validatedIdentifier($this->table),
            $shipmentKey->getSiteId(),
            $shipmentKey->getOrderId(),
            $shipmentKey->getShippingItemId(),
        ), ARRAY_A);
        $this->throwOnDatabaseError('load place plan');

        if (null === $row) {
            return null;
        }
        if (! is_array($row) || ! array_key_exists('plan_json', $row) || ! is_string($row['plan_json'])) {
            throw new UnexpectedValueException('Persisted place plan is incomplete.');
        }

        return $this->codec->decode($row['plan_json'], $package);
    }

    public function save(ShipmentKey $shipmentKey, PlacePlan $placePlan): void
    {
        $wpdb = $this->wpdb;
        try {
            $record = $this->codec->encode($placePlan);
        } catch (\JsonException $exception) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve the previous Throwable; this does not render output.
            throw new RuntimeException('Could not encode place plan for persistence.', 0, $exception);
        }

        $now = gmdate('Y-m-d H:i:s');
        $affectedRows = $wpdb->query($wpdb->prepare(
            "INSERT INTO %i (site_id, order_id, shipping_item_id, plan_json, created_at_utc, updated_at_utc)
			VALUES (%s, %d, %d, %s, %s, %s)
			ON DUPLICATE KEY UPDATE plan_json = VALUES(plan_json), updated_at_utc = VALUES(updated_at_utc)",
            TableNames::validatedIdentifier($this->table),
            $shipmentKey->getSiteId(),
            $shipmentKey->getOrderId(),
            $shipmentKey->getShippingItemId(),
            $record,
            $now,
            $now,
        ));
        if (false === $affectedRows) {
            $this->throwDatabaseFailure('save place plan');
        }
        $this->throwOnDatabaseError('save place plan');
    }

    public function delete(ShipmentKey $shipmentKey): void
    {
        $wpdb = $this->wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Delete the confirmed override inside the quote transaction.
        $affected = $wpdb->query($wpdb->prepare(
            'DELETE FROM %i WHERE site_id = %s AND order_id = %d AND shipping_item_id = %d',
            TableNames::validatedIdentifier($this->table),
            $shipmentKey->getSiteId(),
            $shipmentKey->getOrderId(),
            $shipmentKey->getShippingItemId(),
        ));
        if (1 !== $affected) {
            $this->throwDatabaseFailure('clear place plan');
        }
    }

    private function throwOnDatabaseError(string $operation): void
    {
        if ('' !== (string) $this->wpdb->last_error) {
            $this->throwDatabaseFailure($operation);
        }
    }

    private function throwDatabaseFailure(string $operation): void
    {
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception data is internal; presentation adapters escape output.
        throw new RuntimeException(sprintf('Could not %s.', $operation));
    }
}
