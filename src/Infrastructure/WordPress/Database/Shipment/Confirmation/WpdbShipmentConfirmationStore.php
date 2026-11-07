<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\Shipment\Confirmation;

use Yandex\Delivery\WooCommerce\Application\Shipment\Confirm\ConfirmationResponse;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\ShipmentKey;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\TableNames;

/**
 * Confirmation has a separate CAS row because a concurrent worker must lose
 * before it can issue an external request. Aggregate writes are kept in the
 * same local transaction as the CAS state change.
 */
final class WpdbShipmentConfirmationStore
{
    /** @var \wpdb */
    private $wpdb;
    /** @var string */
    private $confirmations;
    /** @var string */
    private $shipments;

    public function __construct(\wpdb $wpdb, TableNames $tableNames)
    {
        $this->wpdb = $wpdb;
        $this->confirmations = $tableNames->shipmentConfirmations();
        $this->shipments = $tableNames->shipments();
    }

    public function find(string $shipmentKey, string $operatorRequestId): ?ShipmentConfirmationRecord
    {
        $key = $this->key($shipmentKey);
        // Validate again before binding the identifier at the query boundary.
        $wpdb = $this->wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM %i WHERE site_id = %s AND order_id = %d AND shipping_item_id = %d AND'
                . ' operator_request_id = %s LIMIT 1',
            TableNames::validatedIdentifier($this->confirmations),
            $key['site_id'],
            $key['order_id'],
            $key['shipping_item_id'],
            $operatorRequestId,
        ), ARRAY_A);
        $this->throwOnError('load confirmation');

        return is_array($row) ? $this->hydrate($shipmentKey, $row) : null;
    }

    /** Creates the durable READY boundary after create-offer persistence. */
    public function ensureReady(
        string $shipmentKey,
        string $operatorRequestId,
        string $offerId
    ): ShipmentConfirmationRecord {
        $existing = $this->find($shipmentKey, $operatorRequestId);
        if (null !== $existing) {
            if ($existing->getOfferId() !== $offerId) {
                throw new ShipmentConfirmationPersistenceException(
                    'Confirmation identity conflicts with the persisted offer.',
                );
            }

            return $existing;
        }
        $key = $this->key($shipmentKey);
        $now = gmdate('Y-m-d H:i:s');
        $result = $this->wpdb->insert($this->confirmations, [
            'site_id' => $key['site_id'],
            'order_id' => $key['order_id'],
            'shipping_item_id' => $key['shipping_item_id'],
            'operator_request_id' => $operatorRequestId,
            'offer_id' => $offerId,
            'state' => ShipmentConfirmationRecord::READY,
            'request_id' => null,
            'evidence_code' => null,
            'row_version' => 1,
            'created_at_utc' => $now,
            'updated_at_utc' => $now,
        ]);
        if (false === $result) {
            $winner = $this->find($shipmentKey, $operatorRequestId);
            if (null !== $winner && $winner->getOfferId() === $offerId) {
                return $winner;
            }
            throw new ShipmentConfirmationPersistenceException('Persist confirmation readiness.');
        }
        $this->throwOnError('persist confirmation readiness');

        return new ShipmentConfirmationRecord(
            $shipmentKey,
            $operatorRequestId,
            $offerId,
            ShipmentConfirmationRecord::READY,
            null,
            null,
            1,
        );
    }

    /**
     * Claims the sole external call. A failed compare-and-swap returns null and
     * therefore never permits this caller to send the provider request.
     */
    public function claimRequestSent(ShipmentConfirmationRecord $record): ?ShipmentConfirmationRecord
    {
        if (ShipmentConfirmationRecord::READY !== $record->getState()) {
            return null;
        }
        $key = $this->key($record->getShipmentKey());
        $this->begin();
        try {
            if (! $this->compareAndSwap($record, ShipmentConfirmationRecord::REQUEST_SENT, 'CONFIRM_REQUEST_SENT')) {
                $this->rollback();
                return null;
            }
            $this->updateShipmentState($key, 'OFFER_RECEIVED', 'CONFIRM_SENT', []);
            $this->commit();
        } catch (\Throwable $exception) {
            $this->rollback();
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve the previous Throwable; this does not render output.
            throw new ShipmentConfirmationPersistenceException('Persist confirmation request boundary.', 0, $exception);
        }

        return new ShipmentConfirmationRecord(
            $record->getShipmentKey(),
            $record->getOperatorRequestId(),
            $record->getOfferId(),
            ShipmentConfirmationRecord::REQUEST_SENT,
            null,
            'CONFIRM_REQUEST_SENT',
            $record->getRowVersion() + 1,
        );
    }

    public function confirm(
        ShipmentConfirmationRecord $record,
        ConfirmationResponse $response
    ): ?ShipmentConfirmationRecord {
        if (ShipmentConfirmationRecord::REQUEST_SENT !== $record->getState()) {
            return null;
        }
        $key = $this->key($record->getShipmentKey());
        $this->begin();
        try {
            if (
                ! $this->compareAndSwap(
                    $record,
                    ShipmentConfirmationRecord::CONFIRMED,
                    $response->getEvidence(),
                    $response->getRequestId(),
                )
            ) {
                $this->rollback();
                return null;
            }
            $this->updateShipmentState($key, 'CONFIRM_SENT', 'CONFIRMED', [
                'request_id' => $response->getRequestId(),
                'tracking_url' => $response->getTrackingUrl(),
                'logistics_status' => $response->getLogisticsStatus(),
                'recovery_evidence' => null,
            ]);
            $this->commit();
        } catch (\Throwable $exception) {
            $this->rollback();
            throw new ShipmentConfirmationPersistenceException(
                'Persist observed confirmation response.',
                0,
                $exception, // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception cause, not rendered output.
            );
        }

        return new ShipmentConfirmationRecord(
            $record->getShipmentKey(),
            $record->getOperatorRequestId(),
            $record->getOfferId(),
            ShipmentConfirmationRecord::CONFIRMED,
            $response->getRequestId(),
            $response->getEvidence(),
            $record->getRowVersion() + 1,
        );
    }

    /**
     * Reopens a claim only when the adapter supplied affirmative pre-I/O proof.
     * A generic provider exception must instead remain REQUEST_SENT and be
     * handled as an unknown outcome.
     */
    public function releaseProvenPreIoFailure(ShipmentConfirmationRecord $record): ?ShipmentConfirmationRecord
    {
        if (ShipmentConfirmationRecord::REQUEST_SENT !== $record->getState()) {
            return null;
        }
        $key = $this->key($record->getShipmentKey());
        $this->begin();
        try {
            if (
                ! $this->compareAndSwap($record, ShipmentConfirmationRecord::READY, 'CONFIRM_PROVIDER_PRE_IO_FAILURE')
            ) {
                $this->rollback();
                return null;
            }
            $this->updateShipmentState($key, 'CONFIRM_SENT', 'OFFER_RECEIVED', []);
            $this->commit();
        } catch (\Throwable $exception) {
            $this->rollback();
            throw new ShipmentConfirmationPersistenceException(
                'Release proven pre-I/O confirmation failure.',
                0,
                $exception, // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception cause, not rendered output.
            );
        }

        return new ShipmentConfirmationRecord(
            $record->getShipmentKey(),
            $record->getOperatorRequestId(),
            $record->getOfferId(),
            ShipmentConfirmationRecord::READY,
            null,
            'CONFIRM_PROVIDER_PRE_IO_FAILURE',
            $record->getRowVersion() + 1,
        );
    }

    public function requireManualAction(ShipmentConfirmationRecord $record, string $evidence): void
    {
        $key = $this->key($record->getShipmentKey());
        $this->begin();
        try {
            if (
                ! $this->compareAndSwap(
                    $record,
                    ShipmentConfirmationRecord::MANUAL_ACTION_REQUIRED,
                    'MANUAL_ACTION_REQUIRED',
                )
            ) {
                throw new ShipmentConfirmationPersistenceException(
                    'Confirmation state changed before manual action was persisted.',
                );
            }
            $this->updateShipmentState(
                $key,
                'CONFIRM_SENT',
                'MANUAL_ACTION_REQUIRED',
                [ 'recovery_evidence' => $evidence ],
            );
            $this->commit();
        } catch (\Throwable $exception) {
            $this->rollback();
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve the previous Throwable; this does not render output.
            throw new ShipmentConfirmationPersistenceException('Persist manual confirmation action.', 0, $exception);
        }
    }

    private function compareAndSwap(
        ShipmentConfirmationRecord $record,
        string $state,
        string $evidence,
        ?string $requestId = null
    ): bool {
        $data = [
            'state' => $state,
            'evidence_code' => $evidence,
            'updated_at_utc' => gmdate('Y-m-d H:i:s'),
            'row_version' => $record->getRowVersion() + 1,
        ];
        $formats = ['%s', '%s', '%s', '%d'];
        if (null !== $requestId) {
            $data['request_id'] = $requestId;
            $formats[] = '%s';
        }

        return 1 === (int) $this->wpdb->update(
            $this->confirmations,
            $data,
            $this->key($record->getShipmentKey()) + [
                'operator_request_id' => $record->getOperatorRequestId(),
                'row_version' => $record->getRowVersion(),
                'state' => $record->getState(),
            ],
            $formats,
            ['%s', '%d', '%d', '%s', '%d', '%s'],
        );
    }

    /**
     * @param array{site_id: string, order_id: int, shipping_item_id: int} $key
     * @param array<string, string|null> $values
     */
    private function updateShipmentState(array $key, string $from, string $to, array $values): void
    {
        $data = [
            'state' => $to,
            'is_terminal' => 'CONFIRMED' === $to || 'MANUAL_ACTION_REQUIRED' === $to ? 1 : 0,
            'updated_at_utc' => gmdate('Y-m-d H:i:s'),
        ];
        $formats = ['%s', '%d', '%s'];
        foreach ($values as $column => $value) {
            if (! in_array($column, ['request_id', 'tracking_url', 'logistics_status', 'recovery_evidence'], true)) {
                throw new ShipmentConfirmationPersistenceException('Shipment confirmation column is invalid.');
            }
            $data[$column] = '' === $value ? null : $value;
            $formats[] = '%s';
        }
        if (
            1 !== (int) $this->wpdb->update(
                $this->shipments,
                $data,
                $key + ['state' => $from],
                $formats,
                ['%s', '%d', '%d', '%s'],
            )
        ) {
            throw new ShipmentConfirmationPersistenceException('Shipment aggregate state changed during confirmation.');
        }
        $this->throwOnError('persist shipment confirmation aggregate');
    }

    /** @return array{site_id:string,order_id:int,shipping_item_id:int} */
    private function key(string $serialized): array
    {
        try {
            $key = ShipmentKey::fromKey($serialized);
        } catch (\InvalidArgumentException $exception) {
            throw new ShipmentConfirmationPersistenceException('Shipment confirmation key is invalid.');
        }
        return [
            'site_id'          => $key->getSiteId(),
            'order_id'         => $key->getOrderId(),
            'shipping_item_id' => $key->getShippingItemId(),
        ];
    }

    /** @param array<string,mixed> $row */
    private function hydrate(string $shipmentKey, array $row): ShipmentConfirmationRecord
    {
        foreach ([ 'operator_request_id', 'offer_id', 'state', 'row_version' ] as $column) {
            if (! array_key_exists($column, $row)) {
                throw new ShipmentConfirmationPersistenceException('Confirmation row is incomplete.');
            }
        }
        return new ShipmentConfirmationRecord(
            $shipmentKey,
            (string) $row['operator_request_id'],
            (string) $row['offer_id'],
            (string) $row['state'],
            isset($row['request_id']) && '' !== (string) $row['request_id'] ? (string) $row['request_id'] : null,
            isset($row['evidence_code'])
                && '' !== (string) $row['evidence_code']
                ? (string) $row['evidence_code']
                : null,
            (int) $row['row_version'],
        );
    }

    private function begin(): void
    {
        if (false === $this->wpdb->query('START TRANSACTION')) {
            throw new ShipmentConfirmationPersistenceException('Start confirmation transaction.');
        }
    }
    private function commit(): void
    {
        if (false === $this->wpdb->query('COMMIT')) {
            throw new ShipmentConfirmationPersistenceException('Commit confirmation transaction.');
        }
    }
    private function rollback(): void
    {
        $this->wpdb->query('ROLLBACK');
    }
    private function throwOnError(string $operation): void
    {
        if ('' !== (string) $this->wpdb->last_error) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception data is internal; presentation adapters escape output.
            throw new ShipmentConfirmationPersistenceException($operation . '.');
        }
    }
}
