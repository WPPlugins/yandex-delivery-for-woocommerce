<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database;

use InvalidArgumentException;
use RuntimeException;
use UnexpectedValueException;
use Yandex\Delivery\WooCommerce\Domain\Dto\ShipmentExecutionResult;
use Yandex\Delivery\WooCommerce\Domain\Model\Shipment;
use Yandex\Delivery\WooCommerce\Domain\Model\ShipmentState;
use Yandex\Delivery\WooCommerce\Domain\Policy\PaymentDecision;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\PackageIdentity;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\PackageScope;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\ShipmentKey;
use Yandex\Delivery\WooCommerce\Ports\ShipmentRepository;

/**
 * wpdb-backed shipment aggregate repository.
 */
final class WpdbShipmentRepository implements ShipmentRepository
{
    /** @var \wpdb */
    private $wpdb;

    /** @var string */
    private $siteId;

    /** @var string */
    private $table;

    /** @var string */
    private $eventsTable;

    public function __construct(\wpdb $wpdb, TableNames $tableNames, ?string $siteId = null)
    {
        $this->wpdb   = $wpdb;
        $this->table  = $tableNames->shipments();
        $this->eventsTable = $this->table . '_events';
        $this->siteId = $siteId ?? (string) get_current_blog_id();
    }

    public function find(ShipmentKey $key): ?Shipment
    {
        $wpdb = $this->wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM %i WHERE site_id = %s AND order_id = %d AND shipping_item_id = %d LIMIT 1",
            TableNames::validatedIdentifier($this->table),
            $key->getSiteId(),
            $key->getOrderId(),
            $key->getShippingItemId(),
        ), ARRAY_A);
        $this->throwOnDatabaseError('load shipment');

        return is_array($row) ? $this->hydrate($row) : null;
    }

    public function save(Shipment $shipment): void
    {
        $this->beginTransaction();

        try {
            $this->saveSnapshot($shipment);
            $this->replaceExecutionTimeline($shipment);
            $this->commitTransaction();
        } catch (\Throwable $exception) {
            $this->rollbackTransaction();

            throw $exception;
        }
    }

    private function saveSnapshot(Shipment $shipment): void
    {
        $wpdb = $this->wpdb;
        $key      = $shipment->getKey();
        $identity = $shipment->getPackageIdentity();
        $scope    = $identity->getScope();
        $now      = gmdate('Y-m-d H:i:s');

        $affectedRows = $wpdb->query($wpdb->prepare(
            "INSERT INTO %i
				(site_id, order_id, shipping_item_id, package_key, shipping_method_instance_id,
				selected_rate_id, state, payment_decision, quote_fingerprint, operator_request_id,
				offer_id, request_id, tracking_url, logistics_status, warehouse_station_id, recovery_evidence,
				is_terminal, created_at_utc, updated_at_utc)
			VALUES (%s, %d, %d, %s, %s, %s, %s, %s, %s, NULLIF(%s, ''),
				NULLIF(%s, ''), NULLIF(%s, ''), NULLIF(%s, ''), NULLIF(%s, ''),"
                . " NULLIF(%s, ''), NULLIF(%s, ''), %d, %s, %s)
			ON DUPLICATE KEY UPDATE
				package_key = VALUES(package_key),
				shipping_method_instance_id = VALUES(shipping_method_instance_id),
				selected_rate_id = VALUES(selected_rate_id),
				state = VALUES(state),
				payment_decision = VALUES(payment_decision),
				quote_fingerprint = VALUES(quote_fingerprint),
				operator_request_id = VALUES(operator_request_id),
				offer_id = VALUES(offer_id),
				request_id = VALUES(request_id),
				tracking_url = VALUES(tracking_url),
				logistics_status = VALUES(logistics_status),
				warehouse_station_id = VALUES(warehouse_station_id),
				recovery_evidence = VALUES(recovery_evidence),
				is_terminal = VALUES(is_terminal),
				updated_at_utc = VALUES(updated_at_utc)",
            TableNames::validatedIdentifier($this->table),
            $key->getSiteId(),
            $key->getOrderId(),
            $key->getShippingItemId(),
            $scope->getPackageKey(),
            $scope->getShippingMethodInstanceId(),
            $identity->getSelectedRateId(),
            $shipment->getState()->getValue(),
            $shipment->getPaymentDecision()->getValue(),
            $shipment->getQuoteFingerprint(),
            $shipment->getOperatorRequestId(),
            $shipment->getOfferId(),
            $shipment->getRequestId(),
            $shipment->getTrackingUrl(),
            $shipment->getLogisticsStatus(),
            $shipment->getWarehouseStationId(),
            $shipment->getRecoveryEvidence(),
            $shipment->getState()->isTerminal() ? 1 : 0,
            $now,
            $now,
        ));
        if (false === $affectedRows) {
            $this->throwDatabaseFailure('save shipment');
        }
        $this->throwOnDatabaseError('save shipment');
    }

    private function replaceExecutionTimeline(Shipment $shipment): void
    {
        $wpdb = $this->wpdb;
        $key = $shipment->getKey();
        $affectedRows = $wpdb->query($wpdb->prepare(
            "DELETE FROM %i WHERE site_id = %s AND order_id = %d AND shipping_item_id = %d",
            TableNames::validatedIdentifier($this->eventsTable),
            $key->getSiteId(),
            $key->getOrderId(),
            $key->getShippingItemId(),
        ));
        if (false === $affectedRows) {
            $this->throwDatabaseFailure('replace shipment execution timeline');
        }
        $this->throwOnDatabaseError('replace shipment execution timeline');

        foreach ($shipment->getExecutionTimeline() as $sequence => $event) {
            $this->insertExecutionEvent($shipment, $event, $sequence + 1);
        }
    }

    private function insertExecutionEvent(Shipment $shipment, ShipmentExecutionResult $event, int $sequence): void
    {
        $wpdb = $this->wpdb;
        $key = $shipment->getKey();
        $affectedRows = $wpdb->query($wpdb->prepare(
            "INSERT INTO %i
				(site_id, order_id, shipping_item_id, event_sequence, event_type, outcome, evidence,
				offer_id, request_id, tracking_url, logistics_status, recorded_at_utc)
			VALUES (%s, %d, %d, %d, %s, %s, %s, NULLIF(%s, ''), NULLIF(%s, ''), NULLIF(%s, ''), NULLIF(%s, ''), %s)",
            TableNames::validatedIdentifier($this->eventsTable),
            $key->getSiteId(),
            $key->getOrderId(),
            $key->getShippingItemId(),
            $sequence,
            $event->getEventType(),
            $event->getOutcome(),
            $event->getEvidence(),
            $event->getOfferId(),
            $event->getRequestId(),
            $event->getTrackingUrl(),
            $event->getLogisticsStatus(),
            gmdate('Y-m-d H:i:s'),
        ));
        if (false === $affectedRows) {
            $this->throwDatabaseFailure('save shipment execution event');
        }
        $this->throwOnDatabaseError('save shipment execution event');
    }

    /** @return Shipment[] */
    public function findActiveBatch(int $limit): array
    {
        $wpdb = $this->wpdb;
        if (0 >= $limit) {
            throw new InvalidArgumentException('Active shipment batch limit must be positive.');
        }

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM %i WHERE site_id = %s AND is_terminal = 0 ORDER BY updated_at_utc ASC, id ASC LIMIT %d",
            TableNames::validatedIdentifier($this->table),
            $this->siteId,
            $limit,
        ), ARRAY_A);
        $this->throwOnDatabaseError('load active shipment batch');

        if (! is_array($rows)) {
            $this->throwDatabaseFailure('load active shipment batch');
        }

        return array_map(
            function (array $row): Shipment {
                return $this->hydrate($row);
            },
            $rows,
        );
    }

    /** @param array<string, mixed> $row */
    private function hydrate(array $row): Shipment
    {
        $columns = [
            'site_id',
            'order_id',
            'shipping_item_id',
            'package_key',
            'shipping_method_instance_id',
            'selected_rate_id',
            'state',
            'payment_decision',
            'quote_fingerprint',
            'operator_request_id',
            'offer_id',
            'request_id',
            'tracking_url',
            'logistics_status',
        ];
        foreach ($columns as $column) {
            if (! array_key_exists($column, $row)) {
                throw new UnexpectedValueException('Persisted shipment row is incomplete.');
            }
        }

        $key = new ShipmentKey(
            (string) $row['site_id'],
            (int) $row['order_id'],
            (int) $row['shipping_item_id'],
        );

        return new Shipment(
            $key,
            new PackageIdentity(
                new PackageScope(
                    (string) $row['package_key'],
                    (string) $row['shipping_method_instance_id'],
                ),
                (string) $row['selected_rate_id'],
            ),
            ShipmentState::fromString((string) $row['state']),
            new PaymentDecision((string) $row['payment_decision']),
            (string) $row['quote_fingerprint'],
            $this->nullableString($row['operator_request_id']),
            $this->nullableString($row['offer_id']),
            $this->nullableString($row['request_id']),
            $this->nullableString($row['tracking_url']),
            $this->nullableString($row['logistics_status']),
            $this->nullableRowString($row, 'warehouse_station_id'),
            $this->loadExecutionTimeline($key),
            $this->nullableRowString($row, 'recovery_evidence'),
        );
    }

    /** @return ShipmentExecutionResult[] */
    private function loadExecutionTimeline(ShipmentKey $key): array
    {
        $wpdb = $this->wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT event_type, outcome, evidence, offer_id, request_id, tracking_url, logistics_status
				FROM %i
			WHERE site_id = %s AND order_id = %d AND shipping_item_id = %d
			ORDER BY event_sequence ASC",
            TableNames::validatedIdentifier($this->eventsTable),
            $key->getSiteId(),
            $key->getOrderId(),
            $key->getShippingItemId(),
        ), ARRAY_A);
        $this->throwOnDatabaseError('load shipment execution timeline');

        if (! is_array($rows)) {
            $this->throwDatabaseFailure('load shipment execution timeline');
        }

        return array_map(
            function (array $row): ShipmentExecutionResult {
                $columns = [
                    'event_type',
                    'outcome',
                    'evidence',
                    'offer_id',
                    'request_id',
                    'tracking_url',
                    'logistics_status',
                ];
                foreach ($columns as $column) {
                    if (! array_key_exists($column, $row)) {
                        throw new UnexpectedValueException('Persisted shipment execution event is incomplete.');
                    }
                }

                return new ShipmentExecutionResult(
                    (string) $row['event_type'],
                    (string) $row['outcome'],
                    (string) $row['evidence'],
                    $this->nullableString($row['offer_id']),
                    $this->nullableString($row['request_id']),
                    $this->nullableString($row['tracking_url']),
                    $this->nullableString($row['logistics_status']),
                );
            },
            $rows,
        );
    }

    /** @param mixed $value */
    private function nullableString($value): ?string
    {
        return null === $value ? null : (string) $value;
    }

    /** @param array<string, mixed> $row */
    private function nullableRowString(array $row, string $column): ?string
    {
        return array_key_exists($column, $row) ? $this->nullableString($row[ $column ]) : null;
    }

    private function beginTransaction(): void
    {
        $this->runTransactionStatement('START TRANSACTION', 'begin shipment lifecycle persistence');
    }

    private function commitTransaction(): void
    {
        $this->runTransactionStatement('COMMIT', 'commit shipment lifecycle persistence');
    }

    private function rollbackTransaction(): void
    {
        $wpdb = $this->wpdb;
        // A rollback is best-effort: preserve the original persistence failure.
        $wpdb->query('ROLLBACK');
    }

    private function runTransactionStatement(string $sql, string $operation): void
    {
        $wpdb = $this->wpdb;
        if (! in_array($sql, ['START TRANSACTION', 'COMMIT'], true)) {
            throw new InvalidArgumentException('Invalid transaction statement.');
        }
        $result = 'START TRANSACTION' === $sql ? $wpdb->query('START TRANSACTION') : $wpdb->query('COMMIT');
        if (false === $result) {
            $this->throwDatabaseFailure($operation);
        }
        $this->throwOnDatabaseError($operation);
    }

    private function throwOnDatabaseError(string $operation): void
    {
        if ('' !== (string) $this->wpdb->last_error) {
            $this->throwDatabaseFailure($operation);
        }
    }

    /** @return never */
    private function throwDatabaseFailure(string $operation)
    {
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception data is internal; presentation adapters escape output.
        throw new RuntimeException(sprintf('Unable to %s.', $operation));
    }
}
