<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\CourierPickup;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Yandex\Delivery\WooCommerce\Application\CourierPickup\ReadModel\{
    ActiveCourierPickupReader,
    CourierPickupDetail,
    CourierPickupDetailMember,
    CourierPickupDetailReader,
    CourierPickupStateEvent,
};
use Yandex\Delivery\WooCommerce\Domain\Model\CourierPickupState;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\TableNames;

/** Site-scoped bounded detail and active-pickup reads over plugin-local tables only. */
final class WpdbCourierPickupDetailReader implements CourierPickupDetailReader, ActiveCourierPickupReader
{
    private const MAX_LOCAL_ID_LOOKUP = 50;

    /** @var \wpdb */ private $wpdb;
    /** @var TableNames */ private $tables;

    public function __construct(\wpdb $wpdb, TableNames $tables)
    {
        $this->wpdb = $wpdb;
        $this->tables = $tables;
    }

    public function find(string $siteId, int $pickupId): ?CourierPickupDetail
    {
        $wpdb = $this->wpdb;
        $this->assertSite($siteId);
        if (1 > $pickupId) {
            throw new RuntimeException('Courier pickup detail ID is invalid.');
        }
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT id, station_id, state, request_json, composition_json, composition_sha256,
                shipment_count, total_weight_g, total_volume_mm3, created_at_utc, updated_at_utc
            FROM %i
            WHERE site_id = %s AND id = %d
            LIMIT 1",
            [
                TableNames::validatedIdentifier($this->tables->courierPickups()),
                $siteId,
                $pickupId,
            ],
        ), ARRAY_A);

        return $this->readParent($siteId, $row);
    }

    /** @return CourierPickupDetail[] */
    public function listActive(string $siteId): array
    {
        $wpdb = $this->wpdb;
        $this->assertSite($siteId);
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, station_id, state, request_json, composition_json, composition_sha256,
                shipment_count, total_weight_g, total_volume_mm3, created_at_utc, updated_at_utc
            FROM %i
            WHERE site_id = %s AND state IN (%s, %s, %s, %s)
            ORDER BY station_id ASC, updated_at_utc DESC, id DESC",
            [
                TableNames::validatedIdentifier($this->tables->courierPickups()),
                $siteId,
                CourierPickupState::NEW,
                CourierPickupState::CALL_SENT,
                CourierPickupState::ACTIVE,
                CourierPickupState::CANCEL_SENT,
            ],
        ), ARRAY_A);

        $details = [];
        $stations = [];
        foreach ($this->results($rows) as $row) {
            $detail = $this->hydrateParent($siteId, $row);
            if (isset($stations[ $detail->stationId() ])) {
                throw new RuntimeException('More than one active courier pickup belongs to a warehouse.');
            }
            $stations[ $detail->stationId() ] = true;
            $details[] = $detail;
        }

        return $details;
    }

    /**
     * @param string[] $operatorRequestIds
     * @return array<string,int>
     */
    public function localPickupIds(string $siteId, array $operatorRequestIds): array
    {
        $wpdb = $this->wpdb;
        $this->assertSite($siteId);
        if ([] === $operatorRequestIds) {
            return [];
        }
        if (self::MAX_LOCAL_ID_LOOKUP < count($operatorRequestIds)) {
            throw new RuntimeException('Courier pickup local ID lookup is too large.');
        }

        $requested = [];
        foreach ($operatorRequestIds as $operatorRequestId) {
            if (
                ! is_string($operatorRequestId)
                || '' === $operatorRequestId
                || trim($operatorRequestId) !== $operatorRequestId
                || 191 < strlen($operatorRequestId)
                || 1 !== preg_match('//u', $operatorRequestId)
                || isset($requested[ $operatorRequestId ])
            ) {
                throw new RuntimeException('Courier pickup operation identity lookup is invalid.');
            }
            $requested[ $operatorRequestId ] = true;
        }

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, operator_request_id
            FROM " . '%i' . "
            WHERE site_id = %s AND operator_request_id IN ("
                . implode(', ', array_fill(0, count($operatorRequestIds), '%s')) . ")
            ORDER BY id ASC",
            array_merge(
                [TableNames::validatedIdentifier($this->tables->courierPickups())],
                array_merge([ $siteId ], $operatorRequestIds),
            ),
        ), ARRAY_A);

        $resolved = [];
        foreach ($this->results($rows) as $row) {
            $operatorRequestId = $this->requiredString($row, 'operator_request_id');
            if (! isset($requested[ $operatorRequestId ]) || isset($resolved[ $operatorRequestId ])) {
                throw new RuntimeException('Courier pickup local ID lookup returned an unexpected row.');
            }
            $resolved[ $operatorRequestId ] = $this->positiveInt($row, 'id');
        }
        if (count($resolved) !== count($operatorRequestIds)) {
            throw new RuntimeException('Courier pickup local ID lookup is incomplete.');
        }

        $ordered = [];
        foreach ($operatorRequestIds as $operatorRequestId) {
            $ordered[ $operatorRequestId ] = $resolved[ $operatorRequestId ];
        }

        return $ordered;
    }

    /** @param mixed $row */
    private function readParent(string $siteId, $row): ?CourierPickupDetail
    {
        $this->throwOnDatabaseError();
        if (null === $row) {
            return null;
        }
        if (! is_array($row)) {
            throw new RuntimeException('Courier pickup detail row is invalid.');
        }

        return $this->hydrateParent($siteId, $row);
    }

    /** @param array<string,mixed> $row */
    private function hydrateParent(string $siteId, array $row): CourierPickupDetail
    {
        $pickupId = $this->positiveInt($row, 'id');
        $request = json_decode($this->requiredString($row, 'request_json'), true);
        if (
            ! is_array($request)
            || ! isset($request['date'], $request['interval'], $request['loaders'])
            || ! is_string($request['date'])
            || ! is_string($request['interval'])
            || ! is_bool($request['loaders'])
        ) {
            throw new RuntimeException('Courier pickup request snapshot is invalid.');
        }

        return new CourierPickupDetail(
            $pickupId,
            $this->requiredString($row, 'station_id'),
            $this->requiredString($row, 'state'),
            $request['date'],
            $request['interval'],
            $request['loaders'],
            $this->requiredString($row, 'composition_json'),
            $this->requiredString($row, 'composition_sha256'),
            $this->positiveInt($row, 'shipment_count'),
            $this->positiveInt($row, 'total_weight_g'),
            $this->positiveInt($row, 'total_volume_mm3'),
            $this->date($row, 'created_at_utc'),
            $this->date($row, 'updated_at_utc'),
            $this->members($siteId, $pickupId),
            $this->events($siteId, $pickupId),
        );
    }

    /** @return CourierPickupDetailMember[] */
    private function members(string $siteId, int $pickupId): array
    {
        $wpdb = $this->wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, shipment_id, order_id, shipping_item_id, station_id, member_json,
                member_sha256, total_weight_g, total_volume_mm3, created_at_utc
            FROM %i
            WHERE site_id = %s AND pickup_id = %d
            ORDER BY id ASC
            LIMIT 50",
            [
                TableNames::validatedIdentifier($this->tables->courierPickupShipments()),
                $siteId,
                $pickupId,
            ],
        ), ARRAY_A);
        $rows = $this->results($rows);

        return array_map(function (array $row): CourierPickupDetailMember {
            $json = $this->requiredString($row, 'member_json');
            $sha256 = $this->requiredString($row, 'member_sha256');
            if (! hash_equals($sha256, hash('sha256', $json))) {
                throw new RuntimeException('Courier pickup member snapshot integrity check failed.');
            }

            return new CourierPickupDetailMember(
                $this->positiveInt($row, 'id'),
                $this->positiveInt($row, 'shipment_id'),
                $this->positiveInt($row, 'order_id'),
                $this->positiveInt($row, 'shipping_item_id'),
                $this->requiredString($row, 'station_id'),
                $this->positiveInt($row, 'total_weight_g'),
                $this->positiveInt($row, 'total_volume_mm3'),
                $sha256,
                $this->date($row, 'created_at_utc'),
            );
        }, $rows);
    }

    /** @return CourierPickupStateEvent[] */
    private function events(string $siteId, int $pickupId): array
    {
        $wpdb = $this->wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT event_sequence, state, created_at_utc
            FROM %i
            WHERE site_id = %s AND pickup_id = %d
            ORDER BY event_sequence ASC
            LIMIT 50",
            [
                TableNames::validatedIdentifier($this->tables->courierPickupEvents()),
                $siteId,
                $pickupId,
            ],
        ), ARRAY_A);
        $rows = $this->results($rows);

        return array_map(function (array $row): CourierPickupStateEvent {
            return new CourierPickupStateEvent(
                $this->positiveInt($row, 'event_sequence'),
                $this->requiredString($row, 'state'),
                $this->date($row, 'created_at_utc'),
            );
        }, $rows);
    }

    /**
     * @param mixed $rows
     * @return array<int, array<string, mixed>>
     */
    private function results($rows): array
    {
        $this->throwOnDatabaseError();
        if (! is_array($rows)) {
            throw new RuntimeException('Courier pickup child rows are invalid.');
        }
        foreach ($rows as $row) {
            if (! is_array($row)) {
                throw new RuntimeException('Courier pickup child row is invalid.');
            }
        }

        return $rows;
    }

    private function assertSite(string $siteId): void
    {
        if ('' === trim($siteId) || 191 < strlen($siteId)) {
            throw new RuntimeException('Courier pickup detail site is invalid.');
        }
    }

    /** @param array<string,mixed> $row */
    private function positiveInt(array $row, string $key): int
    {
        $value = filter_var($row[ $key ] ?? null, FILTER_VALIDATE_INT);
        if (false === $value || 1 > $value) {
            throw new RuntimeException('Courier pickup detail integer is invalid.');
        }

        return $value;
    }

    /** @param array<string,mixed> $row */
    private function requiredString(array $row, string $key): string
    {
        if (! isset($row[ $key ]) || ! is_string($row[ $key ]) || '' === trim($row[ $key ])) {
            throw new RuntimeException('Courier pickup detail string is invalid.');
        }

        return $row[ $key ];
    }

    /** @param array<string,mixed> $row */
    private function date(array $row, string $key): DateTimeImmutable
    {
        $value = $this->requiredString($row, $key);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
        if (false === $date || $value !== $date->format('Y-m-d H:i:s')) {
            throw new RuntimeException('Courier pickup detail date is invalid.');
        }

        return $date;
    }

    private function throwOnDatabaseError(): void
    {
        if ('' !== (string) $this->wpdb->last_error) {
            throw new RuntimeException('Courier pickup detail read failed.');
        }
    }
}
