<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\Shipment\Input;

use RuntimeException;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\ShipmentKey;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\TableNames;
use Yandex\Delivery\WooCommerce\Module\Checkout\PreparedEvidence;
use Yandex\Delivery\WooCommerce\Module\Checkout\PreparedEvidenceException;

/** @internal Frozen row access, with explicit payment reconciliation before shipment creation. */
final class WpdbShipmentInputStore
{
    public const SCHEMA_VERSION = 1;

    /** @var \wpdb */ private $wpdb;
    /** @var string */ private $table;

    public function __construct(\wpdb $wpdb, TableNames $tables)
    {
        $this->wpdb = $wpdb;
        $this->table = $tables->shipmentInputs();
    }

    public function find(ShipmentKey $key): ?ShipmentInputRecord
    {
        $wpdb = $this->wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT site_id, order_id, shipping_item_id, schema_version, operator_request_id, payload_json,"
                . " payload_sha256, row_version FROM %i WHERE site_id = %s AND order_id = %d AND shipping_item_id ="
                . " %d LIMIT 1",
            TableNames::validatedIdentifier($this->table),
            $key->getSiteId(),
            $key->getOrderId(),
            $key->getShippingItemId(),
        ), defined('ARRAY_A') ? ARRAY_A : 'ARRAY_A');
        $this->assertDatabase('load shipment input');
        if (null === $row) {
            return null;
        }
        if (
            ! is_array($row)
            || ! isset(
                $row['site_id'],
                $row['order_id'],
                $row['shipping_item_id'],
                $row['schema_version'],
                $row['operator_request_id'],
                $row['payload_json'],
                $row['payload_sha256'],
            )
            || (isset($row['row_version']) && 1 !== (int) $row['row_version'])
        ) {
            throw new RuntimeException('Persisted shipment input is malformed.');
        }
        try {
            $evidence = PreparedEvidence::fromCanonical(
                (string) $row['payload_json'],
                (string) $row['payload_sha256'],
            );
            return new ShipmentInputRecord(
                new ShipmentKey((string) $row['site_id'], (int) $row['order_id'], (int) $row['shipping_item_id']),
                (string) $row['operator_request_id'],
                (int) $row['schema_version'],
                $evidence,
            );
        } catch (PreparedEvidenceException $exception) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stable code and exception chaining are not output.
            throw new RuntimeException($exception->category(), 0, $exception);
        } catch (\Throwable $exception) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception chaining is not output.
            throw new RuntimeException('Persisted shipment input is malformed.', 0, $exception);
        }
    }

    /** Same evidence and operator is a no-op; every replacement is a conflict. */
    public function save(ShipmentInputRecord $record): void
    {
        $winner = $this->saveAndResolve($record);
        if (! $winner->isSameAs($record)) {
            throw new RuntimeException('persistence_conflict');
        }
    }

    /**
     * Atomically writes a complete immutable record. If another process won the
     * unique shipment key, its record is returned so callers use its correlation
     * rather than a locally generated identity.
     */
    public function saveAndResolve(ShipmentInputRecord $record): ShipmentInputRecord
    {
        $wpdb = $this->wpdb;
        if (self::SCHEMA_VERSION !== $record->getSchemaVersion()) {
            throw new RuntimeException('persistence_conflict');
        }
        $current = $this->find($record->getShipmentKey());
        if (null !== $current) {
            return $current;
        }
        $key = $record->getShipmentKey();
        $now = gmdate('Y-m-d H:i:s');
        $affectedRows = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO %i (site_id, order_id, shipping_item_id, schema_version, operator_request_id,"
                . " payload_json, payload_sha256, row_version, created_at_utc, updated_at_utc) VALUES (%s, %d, %d,"
                . " %d, %s, %s, %s, 1, %s, %s)",
            TableNames::validatedIdentifier($this->table),
            $key->getSiteId(),
            $key->getOrderId(),
            $key->getShippingItemId(),
            $record->getSchemaVersion(),
            $record->getOperatorRequestId(),
            $record->getPayloadJson(),
            $record->getPayloadSha256(),
            $now,
            $now,
        ));
        if (false === $affectedRows) {
            $this->assertDatabase('save shipment input');
            throw new RuntimeException('Could not save shipment input.');
        }
        $this->assertDatabase('save shipment input');
        // A unique-key race is resolved by reading the winner, never overwriting it.
        $current = $this->find($record->getShipmentKey());
        if (null === $current) {
            throw new RuntimeException('persistence_conflict');
        }
        return $current;
    }

    /** @internal Used only to compose stores sharing this transaction boundary. */
    public function connection(): \wpdb
    {
        return $this->wpdb;
    }

    /** Caller holds the shipment creation lock and the order-wide transaction. */
    public function replacePayment(ShipmentInputRecord $before, PreparedEvidence $after): void
    {
        $oldPayload = $before->getEvidence()->payload();
        $newPayload = $after->payload();
        unset($oldPayload['payment_decision'], $oldPayload['payment_gateway_id']);
        unset($newPayload['payment_decision'], $newPayload['payment_gateway_id']);
        if ($oldPayload !== $newPayload || self::SCHEMA_VERSION !== $before->getSchemaVersion()) {
            throw new RuntimeException('persistence_conflict');
        }
        $this->replace($before, $after);
    }

    /** The caller holds the creation lock and has revalidated every leg of the new pickup offer. */
    public function replacePickup(ShipmentInputRecord $before, PreparedEvidence $after): void
    {
        if (
            null === $after->getDestination()->getSelection()
            || null === $before->getEvidence()->getDestination()->getSelection()
            || $before->getEvidence()->packageIdentityKey() !== $after->packageIdentityKey()
            || self::SCHEMA_VERSION !== $before->getSchemaVersion()
        ) {
            throw new RuntimeException('persistence_conflict');
        }
        $this->replace($before, $after);
    }

    private function replace(ShipmentInputRecord $before, PreparedEvidence $after): void
    {
        $wpdb = $this->wpdb;
        if (hash_equals($before->getPayloadSha256(), $after->sha256())) {
            return;
        }
        $key = $before->getShipmentKey();
        $affectedRows = $wpdb->query($wpdb->prepare(
            "UPDATE %i SET payload_json = %s, payload_sha256 = %s, updated_at_utc = %s WHERE site_id = %s AND"
                . " order_id = %d AND shipping_item_id = %d AND operator_request_id = %s AND schema_version = %d AND"
                . " row_version = 1 AND payload_sha256 = %s AND payload_json = %s",
            TableNames::validatedIdentifier($this->table),
            $after->json(),
            $after->sha256(),
            gmdate('Y-m-d H:i:s'),
            $key->getSiteId(),
            $key->getOrderId(),
            $key->getShippingItemId(),
            $before->getOperatorRequestId(),
            $before->getSchemaVersion(),
            $before->getPayloadSha256(),
            $before->getPayloadJson(),
        ));
        if (1 !== $affectedRows) {
            throw new RuntimeException('persistence_conflict');
        }
    }

    private function assertDatabase(string $operation): void
    {
        if ('' !== (string) $this->wpdb->last_error) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception data is internal; presentation adapters escape output.
            throw new RuntimeException("Could not {$operation}.");
        }
    }
}
