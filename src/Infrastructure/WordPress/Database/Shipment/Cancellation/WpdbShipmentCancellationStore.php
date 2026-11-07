<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\Shipment\Cancellation;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Yandex\Delivery\WooCommerce\Application\Shipment\Cancel\ShipmentCancellationClaimStore;
use Yandex\Delivery\WooCommerce\Application\Shipment\Cancel\ShipmentCancellationRecord;
use Yandex\Delivery\WooCommerce\Application\Shipment\Status\ShipmentStatusPollingAttempt;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\ShipmentKey;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\TableNames;

/**
 * Holds the durable no-replay boundary.  The insert is inside the same local
 * transaction as confirmed-shipment request-id resolution, so only its winner
 * can call the provider.
 */
final class WpdbShipmentCancellationStore implements ShipmentCancellationClaimStore
{
    /** @var \wpdb */ private $wpdb;
    /** @var string */ private $table;
    /** @var string */ private $shipments;
    /** @var callable */ private $attemptId;

    public function __construct(\wpdb $wpdb, TableNames $tableNames, ?callable $attemptId = null)
    {
        $this->wpdb = $wpdb;
        $this->table = $tableNames->shipmentCancellations();
        $this->shipments = $tableNames->shipments();
        $this->attemptId = $attemptId ?: static function (): string {
            return bin2hex(random_bytes(24));
        };
    }

    public function find(string $shipmentKey): ?ShipmentCancellationRecord
    {
        $wpdb = $this->wpdb;
        $key = $this->key($shipmentKey);
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM %i WHERE site_id = %s AND order_id = %d AND shipping_item_id = %d LIMIT 1",
            TableNames::validatedIdentifier($this->table),
            $key['site_id'],
            $key['order_id'],
            $key['shipping_item_id'],
        ), ARRAY_A);
        $this->throwOnError('load cancellation');
        return is_array($row) ? $this->hydrate($shipmentKey, $row) : null;
    }

    public function save(ShipmentCancellationRecord $record): void
    {
        // A cancellation record is never replaced blindly. Claim/finalize methods
        // below are the production mutation path.
        if (null === $this->find($record->getShipmentKey())) {
            throw new RuntimeException('Cancellation records must be claimed atomically.');
        }
    }

    public function claim(string $shipmentKey, DateTimeImmutable $now): ?ShipmentCancellationRecord
    {
        $key = $this->key($shipmentKey);
        $this->begin();
        try {
            if (null !== $this->find($shipmentKey)) {
                $this->rollback();
                return null;
            }
            $requestId = $this->confirmedRequestId($key);
            if (null === $requestId) {
                $this->rollback();
                return null;
            }
            $attempt = (string) call_user_func($this->attemptId);
            if ('' === trim($attempt)) {
                throw new RuntimeException('Cancellation attempt identity is invalid.');
            }
            $stamp = $this->stamp($now);
            $inserted = $this->wpdb->insert($this->table, array_merge($key, [
                'provider_request_id' => $requestId,
                'state' => ShipmentCancellationRecord::CLAIMED,
                'attempt_id' => $attempt,
                'evidence_code' => 'CANCELLATION_CLAIMED',
                'row_version' => 1,
                'claimed_at_utc' => $stamp,
                'updated_at_utc' => $stamp,
            ]));
            if (false === $inserted) {
                $this->rollback();
                return null;
            }
            $this->throwOnError('claim cancellation');
            $this->commit();
            return new ShipmentCancellationRecord(
                $shipmentKey,
                ShipmentCancellationRecord::CLAIMED,
                $requestId,
                $attempt,
                'CANCELLATION_CLAIMED',
            );
        } catch (\Throwable $exception) {
            $this->rollback();
            throw $exception;
        }
    }

    public function accept(ShipmentCancellationRecord $claim): ?ShipmentCancellationRecord
    {
        return $this->transition($claim, ShipmentCancellationRecord::ACCEPTED, 'CANCELLATION_ACCEPTED');
    }
    public function reject(ShipmentCancellationRecord $claim, string $evidenceCode): ?ShipmentCancellationRecord
    {
        return $this->transition($claim, ShipmentCancellationRecord::REJECTED, $evidenceCode);
    }
    public function markUnknown(ShipmentCancellationRecord $claim, string $evidenceCode): ?ShipmentCancellationRecord
    {
        return $this->transition($claim, ShipmentCancellationRecord::UNKNOWN, $evidenceCode);
    }

    public function confirmObservedCancelled(ShipmentStatusPollingAttempt $attempt): ?ShipmentCancellationRecord
    {
        if (! $attempt->hasObservedCancellation()) {
            return null;
        }
        $current = $this->find($attempt->getShipmentKey());
        if (null === $current || (! $current->isAccepted() && ! $current->requiresManualAction())) {
            return null;
        }
        return $this->transition(
            $current,
            ShipmentCancellationRecord::CONFIRMED,
            'CANCELLATION_POLL_CANCELLED_OBSERVED',
        );
    }

    private function transition(
        ShipmentCancellationRecord $current,
        string $state,
        string $evidence
    ): ?ShipmentCancellationRecord {
        $wpdb = $this->wpdb;
        $canConfirm = ShipmentCancellationRecord::CONFIRMED === $state
            && ($current->isAccepted() || $current->requiresManualAction());
        if (! $current->isClaimed() && ! $canConfirm) {
            return null;
        }
        $key = $this->key($current->getShipmentKey());
        $affectedRows = $wpdb->query($wpdb->prepare(
            "UPDATE %i SET state = %s, evidence_code = %s, updated_at_utc = %s, row_version = row_version + 1"
                . " WHERE site_id = %s AND order_id = %d AND shipping_item_id = %d AND attempt_id = %s AND"
                . " row_version = %d AND state = %s",
            TableNames::validatedIdentifier($this->table),
            $state,
            $evidence,
            gmdate('Y-m-d H:i:s'),
            $key['site_id'],
            $key['order_id'],
            $key['shipping_item_id'],
            $current->getAttemptId(),
            $current->getRowVersion(),
            $current->getState(),
        ));
        if (1 !== (int) $affectedRows) {
            return null;
        }
        $this->throwOnError('finalize cancellation');
        return new ShipmentCancellationRecord(
            $current->getShipmentKey(),
            $state,
            $current->getProviderRequestId(),
            $current->getAttemptId(),
            $evidence,
            $current->getRowVersion() + 1,
        );
    }

    /** @param array{site_id:string,order_id:int,shipping_item_id:int} $key */
    private function confirmedRequestId(array $key): ?string
    {
        $wpdb = $this->wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT request_id FROM %i WHERE site_id = %s AND order_id = %d AND shipping_item_id = %d AND"
                . " state = %s AND request_id IS NOT NULL AND request_id <> '' LIMIT 1",
            TableNames::validatedIdentifier($this->shipments),
            $key['site_id'],
            $key['order_id'],
            $key['shipping_item_id'],
            'CONFIRMED',
        ), ARRAY_A);
        $this->throwOnError('resolve confirmed provider request');
        return is_array($row)
            && isset($row['request_id'])
            && '' !== trim((string) $row['request_id'])
            ? (string) $row['request_id']
            : null;
    }

    /** @return array{site_id:string,order_id:int,shipping_item_id:int} */
    private function key(string $shipmentKey): array
    {
        try {
            $key = ShipmentKey::fromKey($shipmentKey);
        } catch (\InvalidArgumentException $exception) {
            throw new RuntimeException('Cancellation shipment key is invalid.');
        }
        return [
            'site_id'          => $key->getSiteId(),
            'order_id'         => $key->getOrderId(),
            'shipping_item_id' => $key->getShippingItemId(),
        ];
    }
    /** @param array<string,mixed> $row */
    private function hydrate(string $shipmentKey, array $row): ShipmentCancellationRecord
    {
        foreach ([ 'state', 'row_version' ] as $column) {
            if (! isset($row[ $column ])) {
                throw new RuntimeException('Cancellation row is incomplete.');
            }
        }
        return new ShipmentCancellationRecord(
            $shipmentKey,
            (string) $row['state'],
            isset($row['provider_request_id']) ? (string) $row['provider_request_id'] : null,
            isset($row['attempt_id']) ? (string) $row['attempt_id'] : null,
            isset($row['evidence_code']) ? (string) $row['evidence_code'] : null,
            (int) $row['row_version'],
        );
    }
    private function stamp(DateTimeImmutable $now): string
    {
        return $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
    private function begin(): void
    {
        $wpdb = $this->wpdb;
        if (false === $wpdb->query('START TRANSACTION')) {
            throw new RuntimeException('Start cancellation transaction.');
        }
    }
    private function commit(): void
    {
        $wpdb = $this->wpdb;
        if (false === $wpdb->query('COMMIT')) {
            throw new RuntimeException('Commit cancellation transaction.');
        }
    }
    private function rollback(): void
    {
        $wpdb = $this->wpdb;
        $wpdb->query('ROLLBACK');
    }
    private function throwOnError(string $operation): void
    {
        if ('' !== (string) $this->wpdb->last_error) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception data is internal; presentation adapters escape output.
            throw new RuntimeException($operation);
        }
    }
}
