<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\CourierPickup;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Repository exceptions are never rendered output.
// phpcs:disable WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Durable canonical JSON cannot depend on WP availability.

use RuntimeException;
use UnexpectedValueException;
use Yandex\Delivery\WooCommerce\Domain\Dto\CourierPickup\PickupComposition;
use Yandex\Delivery\WooCommerce\Domain\Dto\CourierPickup\PickupShipmentSnapshot;
use Yandex\Delivery\WooCommerce\Domain\Model\CourierPickup;
use Yandex\Delivery\WooCommerce\Domain\Model\CourierPickupState;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\TableNames;
use Yandex\Delivery\WooCommerce\Ports\CourierPickupCompositionRepository;
use Yandex\Delivery\WooCommerce\Ports\CourierPickupHistoryRepository;
use Yandex\Delivery\WooCommerce\Ports\CourierPickupLocalIdentityReader;

/** wpdb-backed repository with a database-enforced operator identity. */
final class WpdbCourierPickupRepository implements
    CourierPickupHistoryRepository,
    CourierPickupCompositionRepository,
    CourierPickupLocalIdentityReader
{
    /** @var \wpdb */ private $wpdb;
    /** @var string */ private $table;
    /** @var string */ private $shipmentsTable;
    /** @var string */ private $eventsTable;
    /** @var string */ private $siteId;

    public function __construct(\wpdb $wpdb, TableNames $tableNames, ?string $siteId = null)
    {
        $this->wpdb   = $wpdb;
        $this->table  = $tableNames->courierPickups();
        $this->shipmentsTable = $tableNames->courierPickupShipments();
        $this->eventsTable = $tableNames->courierPickupEvents();
        $this->siteId = $siteId ?? (string) get_current_blog_id();
    }

    public function find(string $operatorRequestId): ?CourierPickup
    {
        $wpdb = $this->wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM %i WHERE site_id = %s AND operator_request_id = %s LIMIT 1",
            TableNames::validatedIdentifier($this->table),
            $this->siteId,
            $operatorRequestId,
        ), ARRAY_A);
        $this->throwOnDatabaseError('load courier pickup');

        return is_array($row) ? $this->hydrate($row) : null;
    }

    public function operatorRequestIdForPickupId(int $pickupId): ?string
    {
        $wpdb = $this->wpdb;
        if (1 > $pickupId) {
            throw new \InvalidArgumentException('Courier pickup local ID is invalid.');
        }
        $value = $wpdb->get_var($wpdb->prepare(
            "SELECT operator_request_id FROM %i WHERE site_id = %s AND id = %d LIMIT 1",
            TableNames::validatedIdentifier($this->table),
            $this->siteId,
            $pickupId,
        ));
        $this->throwOnDatabaseError('resolve courier pickup local identity');

        return is_string($value) && '' !== trim($value) ? $value : null;
    }

    public function findLatestForStation(string $stationId): ?CourierPickup
    {
        $wpdb = $this->wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM %i
				WHERE site_id = %s AND station_id = %s
				ORDER BY created_at_utc DESC, id DESC LIMIT 1",
            TableNames::validatedIdentifier($this->table),
            $this->siteId,
            $stationId,
        ), ARRAY_A);
        $this->throwOnDatabaseError('load latest courier pickup for station');

        return is_array($row) ? $this->hydrate($row) : null;
    }

    /** @return CourierPickup[] */
    public function listRecent(int $limit, int $offset, ?string $stationId = null): array
    {
        $wpdb = $this->wpdb;
        $this->assertHistoryQuery($limit, $offset, $stationId);
        if (null === $stationId) {
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM %i
					WHERE site_id = %s
					ORDER BY created_at_utc DESC, id DESC LIMIT %d OFFSET %d",
                TableNames::validatedIdentifier($this->table),
                $this->siteId,
                $limit,
                $offset,
            ), ARRAY_A);
        } else {
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM %i
					WHERE site_id = %s AND station_id = %s
					ORDER BY created_at_utc DESC, id DESC LIMIT %d OFFSET %d",
                TableNames::validatedIdentifier($this->table),
                $this->siteId,
                $stationId,
                $limit,
                $offset,
            ), ARRAY_A);
        }
        $this->throwOnDatabaseError('load courier pickup history');
        if (! is_array($rows)) {
            throw new RuntimeException('Courier pickup history query returned an invalid result.');
        }

        return array_map(function (array $row): CourierPickup {
            return $this->hydrate($row);
        }, $rows);
    }

    public function countRecent(?string $stationId = null): int
    {
        $wpdb = $this->wpdb;
        $this->assertHistoryQuery(1, 0, $stationId);
        if (null === $stationId) {
            $count = $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM %i WHERE site_id = %s",
                TableNames::validatedIdentifier($this->table),
                $this->siteId,
            ));
        } else {
            $count = $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM %i WHERE site_id = %s AND station_id = %s",
                TableNames::validatedIdentifier($this->table),
                $this->siteId,
                $stationId,
            ));
        }
        $this->throwOnDatabaseError('count courier pickup history');
        if (! is_numeric($count) || 0 > (int) $count) {
            throw new RuntimeException('Courier pickup history count is invalid.');
        }

        return (int) $count;
    }

    public function reserve(CourierPickup $pickup): CourierPickup
    {
        $wpdb = $this->wpdb;
        $affectedRows = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO %i
					(site_id, operator_request_id, station_id, provider_pickup_id, state, request_json,
					active_station_id, row_version, created_at_utc, updated_at_utc)
				VALUES (%s, %s, %s, NULLIF(%s, ''), %s, %s, %s, 1, %s, %s)",
            TableNames::validatedIdentifier($this->table),
            $this->siteId,
            $pickup->getOperatorRequestId(),
            $pickup->getStationId(),
            $pickup->getProviderPickupId() ?? '',
            $pickup->getState()->getValue(),
            $this->requestJson($pickup),
            $pickup->getStationId(),
            gmdate('Y-m-d H:i:s'),
            gmdate('Y-m-d H:i:s'),
        ));
        if (false === $affectedRows) {
            $this->throwDatabaseFailure('reserve courier pickup');
        }
        $this->throwOnDatabaseError('reserve courier pickup');
        $stored = $this->find($pickup->getOperatorRequestId());
        if (null === $stored) {
            throw new RuntimeException('Reserved courier pickup could not be reloaded.');
        }

        return $stored;
    }

    public function reserveComposition(CourierPickup $pickup, PickupComposition $composition): CourierPickup
    {
        $wpdb = $this->wpdb;
        $request = $pickup->getRequest();
        if (
            ! hash_equals($pickup->getStationId(), $composition->stationId())
            || $request->getWeightGrams() !== $composition->totalWeightGrams()
            || ! hash_equals($request->getVolumeM3(), $composition->volumeCubicMeters())
        ) {
            throw new \InvalidArgumentException('Pickup request does not match its server-owned composition.');
        }

        $this->beginTransaction();
        try {
            $now = gmdate('Y-m-d H:i:s');
            $this->assertNoCompetingLegacyStationPickup($pickup);
            $inserted = $wpdb->query($wpdb->prepare(
                "INSERT IGNORE INTO %i
					(site_id, operator_request_id, station_id, provider_pickup_id, state, request_json,
					composition_json, composition_sha256, shipment_count, total_weight_g, total_volume_mm3,
					active_station_id, row_version, created_at_utc, updated_at_utc)
				VALUES (%s, %s, %s, NULLIF(%s, ''), %s, %s, %s, %s, %d, %d, %d, %s, 1, %s, %s)",
                TableNames::validatedIdentifier($this->table),
                $this->siteId,
                $pickup->getOperatorRequestId(),
                $pickup->getStationId(),
                $pickup->getProviderPickupId() ?? '',
                $pickup->getState()->getValue(),
                $this->requestJson($pickup),
                $composition->json(),
                $composition->sha256(),
                $composition->shipmentCount(),
                $composition->totalWeightGrams(),
                $composition->totalVolumeCubicMillimeters(),
                $composition->stationId(),
                $now,
                $now,
            ));
            if (false === $inserted) {
                $this->throwDatabaseFailure('reserve pickup composition');
            }
            $this->throwOnDatabaseError('reserve pickup composition');

            $row = $this->compositionRow($pickup->getOperatorRequestId());
            $this->assertSameReservation($row, $pickup, $composition);
            $pickupId = (int) $row['id'];
            $storedState = CourierPickupState::fromString((string) $row['state']);
            foreach ($composition->shipments() as $shipment) {
                $this->insertMember($pickupId, $pickup->getOperatorRequestId(), $shipment, $now);
            }
            $this->assertStoredMembers($pickupId, $composition, ! $storedState->isTerminal());
            if (1 === (int) $inserted) {
                $this->insertInitialEvent($pickupId, $pickup, $now);
            }
            $this->commitTransaction();
        } catch (\Throwable $exception) {
            $this->rollbackTransaction();
            throw $exception;
        }

        return $this->hydrate($row);
    }

    private function assertNoCompetingLegacyStationPickup(CourierPickup $pickup): void
    {
        $wpdb = $this->wpdb;
        $operatorRequestId = $wpdb->get_var($wpdb->prepare(
            "SELECT operator_request_id FROM %i
                WHERE site_id = %s AND station_id = %s AND state IN (%s, %s, %s, %s)
                ORDER BY id DESC LIMIT 1 FOR UPDATE",
            TableNames::validatedIdentifier($this->table),
            $this->siteId,
            $pickup->getStationId(),
            CourierPickupState::NEW,
            CourierPickupState::CALL_SENT,
            CourierPickupState::ACTIVE,
            CourierPickupState::CANCEL_SENT,
        ));
        $this->throwOnDatabaseError('check active pickup station claim');
        if (
            is_string($operatorRequestId)
            && '' !== $operatorRequestId
            && ! hash_equals($pickup->getOperatorRequestId(), $operatorRequestId)
        ) {
            throw new RuntimeException('Another pickup already owns this warehouse.');
        }
    }

    public function saveIfState(CourierPickup $pickup, CourierPickupState $expectedState): bool
    {
        $wpdb = $this->wpdb;
        $terminal = $pickup->getState()->isTerminal();
        $this->beginTransaction();
        try {
            $affected = $wpdb->query($wpdb->prepare(
                "UPDATE %i
					SET station_id = %s, provider_pickup_id = NULLIF(%s, ''), state = %s, request_json = %s,
						active_station_id = CASE WHEN %d = 1 THEN NULL ELSE active_station_id END,
						row_version = row_version + 1, updated_at_utc = %s
					WHERE site_id = %s AND operator_request_id = %s AND state = %s",
                TableNames::validatedIdentifier($this->table),
                $pickup->getStationId(),
                $pickup->getProviderPickupId() ?? '',
                $pickup->getState()->getValue(),
                $this->requestJson($pickup),
                (int) $terminal,
                gmdate('Y-m-d H:i:s'),
                $this->siteId,
                $pickup->getOperatorRequestId(),
                $expectedState->getValue(),
            ));
            if (false === $affected) {
                $this->throwDatabaseFailure('save courier pickup');
            }
            $this->throwOnDatabaseError('save courier pickup');
            if (1 !== (int) $affected) {
                $this->rollbackTransaction();
                return false;
            }
            $this->appendStateEvent($pickup);
            if ($terminal) {
                $affectedRows = $wpdb->query($wpdb->prepare(
                    "UPDATE %i SET active_shipment_id = NULL
					WHERE site_id = %s AND operator_request_id = %s AND active_shipment_id IS NOT NULL",
                    TableNames::validatedIdentifier($this->shipmentsTable),
                    $this->siteId,
                    $pickup->getOperatorRequestId(),
                ));
                if (false === $affectedRows) {
                    $this->throwDatabaseFailure('release pickup shipment claims');
                }
                $this->throwOnDatabaseError('release pickup shipment claims');
            }
            $this->commitTransaction();

            return true;
        } catch (\Throwable $exception) {
            $this->rollbackTransaction();
            throw $exception;
        }
    }

    /** @return array<string,mixed> */
    private function compositionRow(string $operatorRequestId): array
    {
        $wpdb = $this->wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM %i WHERE site_id = %s AND operator_request_id = %s LIMIT 1 FOR UPDATE",
            TableNames::validatedIdentifier($this->table),
            $this->siteId,
            $operatorRequestId,
        ), ARRAY_A);
        $this->throwOnDatabaseError('resolve pickup composition');
        if (! is_array($row)) {
            throw new RuntimeException('Pickup composition conflicted with another active reservation.');
        }

        return $row;
    }

    /** @param array<string,mixed> $row */
    private function assertSameReservation(array $row, CourierPickup $pickup, PickupComposition $composition): void
    {
        $expected = [
            'operator_request_id' => $pickup->getOperatorRequestId(),
            'station_id'          => $pickup->getStationId(),
            'request_json'        => $this->requestJson($pickup),
            'composition_json'    => $composition->json(),
            'composition_sha256'  => $composition->sha256(),
            'shipment_count'      => (string) $composition->shipmentCount(),
            'total_weight_g'      => (string) $composition->totalWeightGrams(),
            'total_volume_mm3'    => (string) $composition->totalVolumeCubicMillimeters(),
        ];
        if (! isset($row['id']) || 1 > (int) $row['id']) {
            throw new RuntimeException('Persisted pickup composition identity is invalid.');
        }
        foreach ($expected as $column => $value) {
            if (! array_key_exists($column, $row) || ! hash_equals((string) $value, (string) $row[ $column ])) {
                throw new RuntimeException('Pickup operator identity already owns a different immutable reservation.');
            }
        }
        if (! isset($row['state'])) {
            throw new RuntimeException('Persisted pickup composition state is invalid.');
        }
        $storedState = CourierPickupState::fromString((string) $row['state']);
        $activeStation = $this->nullable($row['active_station_id'] ?? null);
        if (! $storedState->isTerminal() && ! hash_equals($composition->stationId(), (string) $activeStation)) {
            throw new RuntimeException('Pickup composition active station claim is unavailable.');
        }
    }

    private function insertMember(
        int $pickupId,
        string $operatorRequestId,
        PickupShipmentSnapshot $shipment,
        string $now
    ): void {
        $wpdb = $this->wpdb;
        $affectedRows = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO %i
				(pickup_id, site_id, operator_request_id, shipment_id, order_id, shipping_item_id,
				station_id, member_json, member_sha256, total_weight_g, total_volume_mm3,
				active_shipment_id, created_at_utc)
			VALUES (%d, %s, %s, %d, %d, %d, %s, %s, %s, %d, %d, %d, %s)",
            TableNames::validatedIdentifier($this->shipmentsTable),
            $pickupId,
            $this->siteId,
            $operatorRequestId,
            $shipment->shipmentId(),
            $shipment->orderId(),
            $shipment->shippingItemId(),
            $shipment->stationId(),
            $shipment->json(),
            $shipment->sha256(),
            $shipment->totalWeightGrams(),
            $shipment->totalVolumeCubicMillimeters(),
            $shipment->shipmentId(),
            $now,
        ));
        if (false === $affectedRows) {
            $this->throwDatabaseFailure('reserve pickup shipment membership');
        }
        $this->throwOnDatabaseError('reserve pickup shipment membership');
    }

    private function assertStoredMembers(int $pickupId, PickupComposition $composition, bool $active): void
    {
        $wpdb = $this->wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT shipment_id, member_json, member_sha256, active_shipment_id
				FROM %i WHERE pickup_id = %d ORDER BY shipment_id ASC",
            TableNames::validatedIdentifier($this->shipmentsTable),
            $pickupId,
        ), ARRAY_A);
        $this->throwOnDatabaseError('resolve pickup shipment memberships');
        if (! is_array($rows) || count($rows) !== $composition->shipmentCount()) {
            throw new RuntimeException('Pickup shipment membership reservation is incomplete.');
        }
        foreach ($composition->shipments() as $index => $shipment) {
            $row = $rows[ $index ] ?? null;
            if (
                ! is_array($row)
                || $shipment->shipmentId() !== (int) ($row['shipment_id'] ?? 0)
                || ! hash_equals($shipment->json(), (string) ($row['member_json'] ?? ''))
                || ! hash_equals($shipment->sha256(), (string) ($row['member_sha256'] ?? ''))
                || ($active && $shipment->shipmentId() !== (int) ($row['active_shipment_id'] ?? 0))
                || (! $active && null !== ($row['active_shipment_id'] ?? null))
            ) {
                throw new RuntimeException('Pickup shipment membership conflicts with its immutable snapshot.');
            }
        }
    }

    private function insertInitialEvent(int $pickupId, CourierPickup $pickup, string $now): void
    {
        $wpdb = $this->wpdb;
        $affectedRows = $wpdb->query($wpdb->prepare(
            "INSERT INTO %i
				(pickup_id, site_id, operator_request_id, event_sequence, state, created_at_utc)
			VALUES (%d, %s, %s, 1, %s, %s)",
            TableNames::validatedIdentifier($this->eventsTable),
            $pickupId,
            $this->siteId,
            $pickup->getOperatorRequestId(),
            $pickup->getState()->getValue(),
            $now,
        ));
        if (false === $affectedRows) {
            $this->throwDatabaseFailure('record initial pickup state');
        }
        $this->throwOnDatabaseError('record initial pickup state');
    }

    private function appendStateEvent(CourierPickup $pickup): void
    {
        $wpdb = $this->wpdb;
        $affected = $wpdb->query($wpdb->prepare(
            "INSERT INTO %i
				(pickup_id, site_id, operator_request_id, event_sequence, state, created_at_utc)
			SELECT p.id, p.site_id, p.operator_request_id,
				COALESCE(MAX(e.event_sequence), 0) + 1, %s, %s
			FROM %i p
			LEFT JOIN %i e ON e.pickup_id = p.id
			WHERE p.site_id = %s AND p.operator_request_id = %s
			GROUP BY p.id, p.site_id, p.operator_request_id",
            TableNames::validatedIdentifier($this->eventsTable),
            $pickup->getState()->getValue(),
            gmdate('Y-m-d H:i:s'),
            TableNames::validatedIdentifier($this->table),
            TableNames::validatedIdentifier($this->eventsTable),
            $this->siteId,
            $pickup->getOperatorRequestId(),
        ));
        if (false === $affected) {
            $this->throwDatabaseFailure('record pickup state transition');
        }
        $this->throwOnDatabaseError('record pickup state transition');
        if (1 !== (int) $affected) {
            throw new RuntimeException('Pickup state transition event was not recorded.');
        }
    }

    private function beginTransaction(): void
    {
        $this->transaction('START TRANSACTION', 'begin pickup persistence');
    }

    private function commitTransaction(): void
    {
        $this->transaction('COMMIT', 'commit pickup persistence');
    }

    private function rollbackTransaction(): void
    {
        $wpdb = $this->wpdb;
        $wpdb->query('ROLLBACK');
    }

    private function transaction(string $sql, string $operation): void
    {
        $wpdb = $this->wpdb;
        if (! in_array($sql, ['START TRANSACTION', 'COMMIT'], true)) {
            throw new \InvalidArgumentException('Invalid transaction statement.');
        }
        $result = 'START TRANSACTION' === $sql ? $wpdb->query('START TRANSACTION') : $wpdb->query('COMMIT');
        if (false === $result) {
            $this->throwDatabaseFailure($operation);
        }
        $this->throwOnDatabaseError($operation);
    }

    /** @param array<string,mixed> $row */
    private function hydrate(array $row): CourierPickup
    {
        foreach ([ 'operator_request_id', 'station_id', 'provider_pickup_id', 'state', 'request_json' ] as $column) {
            if (! array_key_exists($column, $row)) {
                throw new UnexpectedValueException('Persisted courier pickup row is incomplete.');
            }
        }
        $request = json_decode((string) $row['request_json'], true);
        if (
            ! is_array($request)
            || ! isset(
                $request['date'],
                $request['interval'],
                $request['volume_m3'],
                $request['weight'],
                $request['loaders'],
            )
        ) {
            throw new UnexpectedValueException('Persisted courier pickup request is invalid.');
        }

        return new CourierPickup(
            (string) $row['operator_request_id'],
            (string) $row['station_id'],
            (string) $request['date'],
            (string) $request['interval'],
            (string) $request['volume_m3'],
            (int) $request['weight'],
            (bool) $request['loaders'],
            CourierPickupState::fromString((string) $row['state']),
            $this->nullable($row['provider_pickup_id']),
        );
    }

    private function requestJson(CourierPickup $pickup): string
    {
        $request = $pickup->getRequest();
        $json = json_encode([
            'date' => $request->getDate(),
            'interval' => $request->getInterval(),
            'volume_m3' => $request->getVolumeM3(),
            'weight' => $request->getWeight(),
            'loaders' => $request->hasLoaders(),
        ]);
        if (! is_string($json)) {
            throw new RuntimeException('Courier pickup request cannot be encoded.');
        }
        return $json;
    }

    private function assertHistoryQuery(int $limit, int $offset, ?string $stationId): void
    {
        if (
            1 > $limit
            || 50 < $limit
            || 0 > $offset
            || (null !== $stationId && ('' === trim($stationId) || 191 < strlen($stationId)))
        ) {
            throw new \InvalidArgumentException('Courier pickup history query is invalid.');
        }
    }

    /** @param mixed $value */
    private function nullable($value): ?string
    {
        return null === $value || '' === $value ? null : (string) $value;
    }
    private function throwOnDatabaseError(string $operation): void
    {
        if ('' !== (string) $this->wpdb->last_error) {
            throw new RuntimeException(sprintf('Unable to %1$s: %2$s', $operation, $this->wpdb->last_error));
        }
    }
    private function throwDatabaseFailure(string $operation): void
    {
        throw new RuntimeException(sprintf('Unable to %s.', $operation));
    }
}
