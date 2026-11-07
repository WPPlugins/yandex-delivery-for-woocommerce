<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\Shipment\Registry;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Yandex\Delivery\WooCommerce\Admin\Shipment\Actions\{
    ShipmentActionPolicy,
    ShipmentActionSnapshot,
};
use Yandex\Delivery\WooCommerce\Admin\Shipment\Registry\{
    ShipmentRegistryFilters,
    ShipmentRegistryOrderLoader,
    ShipmentRegistryOrderSummary,
    ShipmentRegistryPage,
    ShipmentRegistryReader,
    ShipmentRegistryRow,
};
use Yandex\Delivery\WooCommerce\Application\CourierPickup\ReadModel\PickupMembership;
use Yandex\Delivery\WooCommerce\Domain\Model\ShipmentState;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\TableNames;
use Yandex\Delivery\WooCommerce\Security\SafeWebUrl;

/** One bounded site-scoped SQL read followed by one bulk Woo order load. */
final class WpdbShipmentRegistryReader implements ShipmentRegistryReader
{
    /** @var \wpdb */ private $wpdb;
    /** @var TableNames */ private $tables;
    /** @var string */ private $siteId;
    /** @var ShipmentRegistryOrderLoader */ private $orders;
    /** @var ShipmentActionPolicy */ private $actions;
    /** @var callable():DateTimeImmutable */ private $now;

    public function __construct(
        \wpdb $wpdb,
        TableNames $tables,
        string $siteId,
        ShipmentRegistryOrderLoader $orders,
        ?ShipmentActionPolicy $actions = null,
        ?callable $now = null
    ) {
        if ('' === trim($siteId) || 191 < strlen($siteId)) {
            throw new RuntimeException('Shipment registry site identity is invalid.');
        }
        $this->wpdb = $wpdb;
        $this->tables = $tables;
        $this->siteId = $siteId;
        $this->orders = $orders;
        $this->actions = $actions ?? new ShipmentActionPolicy();
        $this->now = $now ?? static function (): DateTimeImmutable {
            return new DateTimeImmutable('now');
        };
    }

    public function read(ShipmentRegistryFilters $filters): ShipmentRegistryPage
    {
        $wpdb = $this->wpdb;
        $requestPrefix = ShipmentRegistryFilters::MATCH_PREFIX === $filters->requestIdMatch();
        $statusPrefix = ShipmentRegistryFilters::MATCH_PREFIX === $filters->logisticsStatusMatch();

        // Bound flags disable optional filters without interpolating SQL fragments.
        $count = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM %i s LEFT JOIN %i p
            ON p.site_id = s.site_id
            AND p.order_id = s.order_id
            AND p.shipping_item_id = s.shipping_item_id
        LEFT JOIN %i c
            ON c.site_id = s.site_id
            AND c.order_id = s.order_id
            AND c.shipping_item_id = s.shipping_item_id
        LEFT JOIN (
            SELECT site_id, shipment_id, MAX(id) AS membership_id
            FROM %i
            GROUP BY site_id, shipment_id
        ) latest_pickup_membership
            ON latest_pickup_membership.site_id = s.site_id
            AND latest_pickup_membership.shipment_id = s.id
        LEFT JOIN %i pm
            ON pm.id = latest_pickup_membership.membership_id
            AND pm.site_id = s.site_id
            AND pm.shipment_id = s.id
            AND pm.order_id = s.order_id
            AND pm.shipping_item_id = s.shipping_item_id
        LEFT JOIN %i pickup_parent
            ON pickup_parent.id = pm.pickup_id
            AND pickup_parent.site_id = pm.site_id
        LEFT JOIN %i w
            ON w.site_id = s.site_id
            AND w.station_id = s.warehouse_station_id
            WHERE s.site_id = %s
                AND (%d = 0 OR s.order_id = %d)
                AND (%d = 0 OR s.shipping_item_id = %d)
                AND (%d = 0 OR (%d = 1 AND s.request_id LIKE %s) OR (%d = 0 AND s.request_id = %s))
                AND (%d = 0 OR s.state = %s)
                AND (%d = 0 OR (%d = 1 AND s.logistics_status LIKE %s) OR (%d = 0 AND s.logistics_status = %s))
                AND (%d = 0 OR (s.state = 'MANUAL_ACTION_REQUIRED'
                    OR COALESCE(p.retry_count, 0) > 0
                    OR COALESCE(c.state, '') IN ('rejected', 'unknown')))
                AND (%d = 0 OR NOT (s.state = 'MANUAL_ACTION_REQUIRED'
                    OR COALESCE(p.retry_count, 0) > 0
                    OR COALESCE(c.state, '') IN ('rejected', 'unknown')))
                AND (%d = 0 OR s.updated_at_utc >= %s)
                AND (%d = 0 OR s.updated_at_utc <= %s)
                AND (%d = 0 OR (CASE WHEN (s.state = 'MANUAL_ACTION_REQUIRED'
                    OR COALESCE(p.retry_count, 0) > 0
                    OR COALESCE(c.state, '') IN ('rejected', 'unknown')) THEN 'attention'
                    WHEN COALESCE(p.terminal_outcome, '') = 'DELIVERED' THEN 'delivered'
                    WHEN COALESCE(p.terminal_outcome, '') IN ('RETURNED', 'CANCELLED')
                        OR COALESCE(c.state, '') = 'confirmed' THEN 'cancelled'
                    WHEN s.state IN ('NEW','OFFER_RECEIVED') THEN 'ready'
                    ELSE 'in_transit' END) = %s)",
            TableNames::validatedIdentifier($this->tables->shipments()),
            TableNames::validatedIdentifier($this->tables->shipmentStatusPolling()),
            TableNames::validatedIdentifier($this->tables->shipmentCancellations()),
            TableNames::validatedIdentifier($this->tables->courierPickupShipments()),
            TableNames::validatedIdentifier($this->tables->courierPickupShipments()),
            TableNames::validatedIdentifier($this->tables->courierPickups()),
            TableNames::validatedIdentifier($this->tables->warehouses()),
            $this->siteId,
            (int) (null !== $filters->orderId()),
            $filters->orderId() ?? 0,
            (int) (null !== $filters->shippingItemId()),
            $filters->shippingItemId() ?? 0,
            (int) (null !== $filters->requestId()),
            (int) $requestPrefix,
            addcslashes($filters->requestId() ?? '', '_%\\') . '%',
            (int) $requestPrefix,
            $filters->requestId() ?? '',
            (int) (null !== $filters->shipmentState()),
            $filters->shipmentState() ?? '',
            (int) (null !== $filters->logisticsStatus()),
            (int) $statusPrefix,
            addcslashes($filters->logisticsStatus() ?? '', '_%\\') . '%',
            (int) $statusPrefix,
            $filters->logisticsStatus() ?? '',
            (int) (ShipmentRegistryFilters::ERROR_PRESENT === $filters->errorPresence()),
            (int) (ShipmentRegistryFilters::ERROR_ABSENT === $filters->errorPresence()),
            (int) (null !== $filters->updatedFrom()),
            null === $filters->updatedFrom() ? '' : $filters->updatedFrom()->format('Y-m-d H:i:s'),
            (int) (null !== $filters->updatedTo()),
            null === $filters->updatedTo() ? '' : $filters->updatedTo()->format('Y-m-d H:i:s'),
            (int) (null !== $filters->category()),
            $filters->category() ?? '',
        ));
        $this->throwOnDatabaseError('count shipment registry rows');
        if (! is_numeric($count) || 0 > (int) $count) {
            throw new RuntimeException('Shipment registry count is invalid.');
        }

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT
                s.id AS shipment_id,
                s.site_id,
                s.order_id,
                s.shipping_item_id,
                s.request_id,
                s.selected_rate_id,
                s.state AS shipment_state,
                s.logistics_status,
                s.tracking_url,
                s.updated_at_utc AS shipment_updated_at,
                p.tracking AS polling_tracking,
                p.id AS polling_id,
                p.status_history_json AS polling_status_history,
                p.terminal_outcome,
                COALESCE(p.terminal, 0) AS polling_terminal,
                COALESCE(p.retry_count, 0) AS retry_count,
                COALESCE(p.max_retries, 0) AS max_retries,
                p.retry_at_utc,
                p.updated_at_utc AS polling_updated_at,
                c.state AS cancellation_state,
                c.updated_at_utc AS cancellation_updated_at,
                pm.pickup_id AS pickup_id,
                pickup_parent.state AS pickup_state
                , w.name AS warehouse_name
            FROM %i s
            LEFT JOIN %i p
            ON p.site_id = s.site_id
            AND p.order_id = s.order_id
            AND p.shipping_item_id = s.shipping_item_id
        LEFT JOIN %i c
            ON c.site_id = s.site_id
            AND c.order_id = s.order_id
            AND c.shipping_item_id = s.shipping_item_id
        LEFT JOIN (
            SELECT site_id, shipment_id, MAX(id) AS membership_id
            FROM %i
            GROUP BY site_id, shipment_id
        ) latest_pickup_membership
            ON latest_pickup_membership.site_id = s.site_id
            AND latest_pickup_membership.shipment_id = s.id
        LEFT JOIN %i pm
            ON pm.id = latest_pickup_membership.membership_id
            AND pm.site_id = s.site_id
            AND pm.shipment_id = s.id
            AND pm.order_id = s.order_id
            AND pm.shipping_item_id = s.shipping_item_id
        LEFT JOIN %i pickup_parent
            ON pickup_parent.id = pm.pickup_id
            AND pickup_parent.site_id = pm.site_id
        LEFT JOIN %i w
            ON w.site_id = s.site_id
            AND w.station_id = s.warehouse_station_id
            WHERE s.site_id = %s
                AND (%d = 0 OR s.order_id = %d)
                AND (%d = 0 OR s.shipping_item_id = %d)
                AND (%d = 0 OR (%d = 1 AND s.request_id LIKE %s) OR (%d = 0 AND s.request_id = %s))
                AND (%d = 0 OR s.state = %s)
                AND (%d = 0 OR (%d = 1 AND s.logistics_status LIKE %s) OR (%d = 0 AND s.logistics_status = %s))
                AND (%d = 0 OR (s.state = 'MANUAL_ACTION_REQUIRED'
                    OR COALESCE(p.retry_count, 0) > 0
                    OR COALESCE(c.state, '') IN ('rejected', 'unknown')))
                AND (%d = 0 OR NOT (s.state = 'MANUAL_ACTION_REQUIRED'
                    OR COALESCE(p.retry_count, 0) > 0
                    OR COALESCE(c.state, '') IN ('rejected', 'unknown')))
                AND (%d = 0 OR s.updated_at_utc >= %s)
                AND (%d = 0 OR s.updated_at_utc <= %s)
                AND (%d = 0 OR (CASE WHEN (s.state = 'MANUAL_ACTION_REQUIRED'
                    OR COALESCE(p.retry_count, 0) > 0
                    OR COALESCE(c.state, '') IN ('rejected', 'unknown')) THEN 'attention'
                    WHEN COALESCE(p.terminal_outcome, '') = 'DELIVERED' THEN 'delivered'
                    WHEN COALESCE(p.terminal_outcome, '') IN ('RETURNED', 'CANCELLED')
                        OR COALESCE(c.state, '') = 'confirmed' THEN 'cancelled'
                    WHEN s.state IN ('NEW','OFFER_RECEIVED') THEN 'ready'
                    ELSE 'in_transit' END) = %s)
            ORDER BY s.updated_at_utc DESC, s.id DESC
            LIMIT %d OFFSET %d",
            TableNames::validatedIdentifier($this->tables->shipments()),
            TableNames::validatedIdentifier($this->tables->shipmentStatusPolling()),
            TableNames::validatedIdentifier($this->tables->shipmentCancellations()),
            TableNames::validatedIdentifier($this->tables->courierPickupShipments()),
            TableNames::validatedIdentifier($this->tables->courierPickupShipments()),
            TableNames::validatedIdentifier($this->tables->courierPickups()),
            TableNames::validatedIdentifier($this->tables->warehouses()),
            $this->siteId,
            (int) (null !== $filters->orderId()),
            $filters->orderId() ?? 0,
            (int) (null !== $filters->shippingItemId()),
            $filters->shippingItemId() ?? 0,
            (int) (null !== $filters->requestId()),
            (int) $requestPrefix,
            addcslashes($filters->requestId() ?? '', '_%\\') . '%',
            (int) $requestPrefix,
            $filters->requestId() ?? '',
            (int) (null !== $filters->shipmentState()),
            $filters->shipmentState() ?? '',
            (int) (null !== $filters->logisticsStatus()),
            (int) $statusPrefix,
            addcslashes($filters->logisticsStatus() ?? '', '_%\\') . '%',
            (int) $statusPrefix,
            $filters->logisticsStatus() ?? '',
            (int) (ShipmentRegistryFilters::ERROR_PRESENT === $filters->errorPresence()),
            (int) (ShipmentRegistryFilters::ERROR_ABSENT === $filters->errorPresence()),
            (int) (null !== $filters->updatedFrom()),
            null === $filters->updatedFrom() ? '' : $filters->updatedFrom()->format('Y-m-d H:i:s'),
            (int) (null !== $filters->updatedTo()),
            null === $filters->updatedTo() ? '' : $filters->updatedTo()->format('Y-m-d H:i:s'),
            (int) (null !== $filters->category()),
            $filters->category() ?? '',
            $filters->pageSize(),
            ($filters->page() - 1) * $filters->pageSize(),
        ), ARRAY_A);
        $this->throwOnDatabaseError('load shipment registry rows');
        if (! is_array($rows)) {
            throw new RuntimeException('Shipment registry rows are invalid.');
        }

        $orderSummaries = $this->orderSummaries($rows);
        $now = call_user_func($this->now);
        if (! $now instanceof DateTimeImmutable) {
            throw new RuntimeException('Shipment registry clock is invalid.');
        }
        $projected = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                throw new RuntimeException('Shipment registry row is invalid.');
            }
            $orderId = $this->positiveInteger($row, 'order_id');
            $projected[] = $this->project(
                $row,
                $orderSummaries[ $orderId ] ?? ShipmentRegistryOrderSummary::missing($orderId),
                $now,
            );
        }

        return new ShipmentRegistryPage(
            $projected,
            $filters->page(),
            $filters->pageSize(),
            (int) $count,
        );
    }

    public function find(int $orderId, int $shippingItemId): ?ShipmentRegistryRow
    {
        $page = $this->read(
            new ShipmentRegistryFilters(
                1,
                1,
                $orderId,
                null,
                ShipmentRegistryFilters::MATCH_EXACT,
                null,
                null,
                ShipmentRegistryFilters::MATCH_EXACT,
                ShipmentRegistryFilters::ERROR_ANY,
                null,
                null,
                $shippingItemId,
            ),
        );

        return $page->rows()[0] ?? null;
    }

    /**
     * @param array<int,mixed> $rows
     * @return array<int,ShipmentRegistryOrderSummary>
     */
    private function orderSummaries(array $rows): array
    {
        $orderIds = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                throw new RuntimeException('Shipment registry row is invalid.');
            }
            $orderIds[] = $this->positiveInteger($row, 'order_id');
        }
        $orderIds = array_values(array_unique($orderIds));
        if ([] === $orderIds) {
            return [];
        }
        $loaded = $this->orders->load($orderIds);
        foreach ($loaded as $orderId => $summary) {
            if (
                ! is_int($orderId)
                || ! in_array($orderId, $orderIds, true)
                || ! $summary instanceof ShipmentRegistryOrderSummary
                || $summary->orderId() !== $orderId
            ) {
                throw new RuntimeException('Shipment registry order projection is invalid.');
            }
        }

        return $loaded;
    }

    /** @param array<string,mixed> $row */
    private function project(
        array $row,
        ShipmentRegistryOrderSummary $order,
        DateTimeImmutable $now
    ): ShipmentRegistryRow {
        $state = $this->requiredString($row, 'shipment_state');
        ShipmentState::fromString($state);
        $trackingUrl = $this->nullableString($row, 'tracking_url');
        if (null !== $trackingUrl && ! SafeWebUrl::isSafe($trackingUrl)) {
            $trackingUrl = null;
        }

        $siteId = $this->requiredString($row, 'site_id');
        if ($this->siteId !== $siteId) {
            throw new RuntimeException('Shipment registry row crossed the current site boundary.');
        }

        return new ShipmentRegistryRow(
            $siteId,
            $this->positiveInteger($row, 'shipment_id'),
            $this->positiveInteger($row, 'shipping_item_id'),
            $order,
            $this->safeCode($this->nullableString($row, 'request_id'), 191),
            $state,
            $this->safeCode($this->nullableString($row, 'logistics_status'), 191),
            $this->safeCode($this->nullableString($row, 'terminal_outcome'), 32),
            $this->safeCode($this->nullableString($row, 'cancellation_state'), 32),
            $this->lastErrorCode($row, $state),
            $this->safeCode($this->nullableString($row, 'polling_tracking'), 191),
            $trackingUrl,
            $this->date($this->requiredString($row, 'shipment_updated_at')),
            $this->actions->decide(
                new ShipmentActionSnapshot(
                    $state,
                    null !== $this->nullableNonNegativeInteger($row, 'polling_id'),
                    1 === $this->nonNegativeInteger($row, 'polling_terminal'),
                    $this->nonNegativeInteger($row, 'retry_count'),
                    $this->nonNegativeInteger($row, 'max_retries'),
                    $this->nullableDate($this->nullableString($row, 'retry_at_utc')),
                    $this->nullableString($row, 'cancellation_state'),
                    $this->cancellationObserved($row),
                ),
                $now,
            ),
            $this->pickupMembership($row),
            $this->deliveryMethod($this->nullableString($row, 'selected_rate_id')),
            $this->safeText($this->nullableString($row, 'warehouse_name'), 191),
        );
    }

    /** @param array<string,mixed> $row */
    private function pickupMembership(array $row): ?PickupMembership
    {
        $pickupId = $this->nullableNonNegativeInteger($row, 'pickup_id');
        $state = $this->nullableString($row, 'pickup_state');
        if (null === $pickupId && null === $state) {
            return null;
        }
        if (null === $pickupId || 1 > $pickupId || null === $state) {
            throw new RuntimeException('Shipment registry pickup membership is invalid.');
        }

        return new PickupMembership($pickupId, $state);
    }

    /** @param array<string,mixed> $row */
    private function lastErrorCode(array $row, string $shipmentState): ?string
    {
        $candidates = [];
        if (ShipmentState::MANUAL_ACTION_REQUIRED === $shipmentState) {
            $candidates[] = [
                $this->requiredString($row, 'shipment_updated_at'),
                1,
                'shipment_manual_action_required',
            ];
        }
        if ($this->nonNegativeInteger($row, 'retry_count') > 0) {
            $candidates[] = [ $this->nullableString($row, 'polling_updated_at'), 2, 'status_poll_retry' ];
        }
        $cancellation = $this->nullableString($row, 'cancellation_state');
        if ('rejected' === $cancellation) {
            $candidates[] = [
                $this->nullableString($row, 'cancellation_updated_at'),
                3,
                'cancellation_rejected',
            ];
        } elseif ('unknown' === $cancellation) {
            $candidates[] = [
                $this->nullableString($row, 'cancellation_updated_at'),
                3,
                'cancellation_outcome_unknown',
            ];
        }
        usort(
            $candidates,
            function (array $left, array $right): int {
                $timestamp = $this->timestamp($right[0]) <=> $this->timestamp($left[0]);

                return 0 !== $timestamp ? $timestamp : $right[1] <=> $left[1];
            },
        );

        return [] === $candidates ? null : $candidates[0][2];
    }

    /** @param mixed $value */
    private function timestamp($value): int
    {
        return null === $value ? 0 : $this->date((string) $value)->getTimestamp();
    }

    private function date(string $value): DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();
        if (false === $date || (is_array($errors) && (0 < $errors['warning_count'] || 0 < $errors['error_count']))) {
            throw new RuntimeException('Shipment registry timestamp is invalid.');
        }

        return $date;
    }

    /** @param array<string,mixed> $row */
    private function positiveInteger(array $row, string $key): int
    {
        $value = $this->nonNegativeInteger($row, $key);
        if (1 > $value) {
            throw new RuntimeException('Shipment registry row identity is invalid.');
        }

        return $value;
    }

    /** @param array<string,mixed> $row */
    private function nonNegativeInteger(array $row, string $key): int
    {
        if (
            ! array_key_exists($key, $row)
            || (! is_int($row[ $key ]) && (! is_string($row[ $key ]) || 1 !== preg_match('/^[0-9]+$/D', $row[ $key ])))
            || 0 > (int) $row[ $key ]
        ) {
            throw new RuntimeException('Shipment registry integer field is invalid.');
        }

        return (int) $row[ $key ];
    }

    /** @param array<string,mixed> $row */
    private function nullableNonNegativeInteger(array $row, string $key): ?int
    {
        if (! array_key_exists($key, $row) || null === $row[ $key ] || '' === $row[ $key ]) {
            return null;
        }

        return $this->nonNegativeInteger($row, $key);
    }

    private function nullableDate(?string $value): ?DateTimeImmutable
    {
        return null === $value ? null : $this->date($value);
    }

    /** @param array<string,mixed> $row */
    private function requiredString(array $row, string $key): string
    {
        if (! array_key_exists($key, $row) || ! is_string($row[ $key ]) || '' === $row[ $key ]) {
            throw new RuntimeException('Shipment registry required field is invalid.');
        }

        return $row[ $key ];
    }

    /** @param array<string,mixed> $row */
    private function nullableString(array $row, string $key): ?string
    {
        if (! array_key_exists($key, $row) || null === $row[ $key ] || '' === $row[ $key ]) {
            return null;
        }

        return is_string($row[ $key ]) ? $row[ $key ] : null;
    }

    private function safeCode(?string $value, int $maximum): ?string
    {
        if (null === $value) {
            return null;
        }
        if ($value !== trim($value) || strlen($value) > $maximum || preg_match('/[\x00-\x20\x7F]/', $value)) {
            return null;
        }

        return $value;
    }

    private function safeText(?string $value, int $maximum): ?string
    {
        if (null === $value) {
            return null;
        }
        if ($value !== trim($value) || strlen($value) > $maximum || preg_match('/[\x00-\x1F\x7F]/', $value)) {
            return null;
        }

        return $value;
    }

    private function deliveryMethod(?string $rateId): ?string
    {
        if (null === $rateId) {
            return null;
        }
        if (0 === strpos($rateId, 'yandex_delivery_courier:')) {
            return 'courier';
        }
        if (0 === strpos($rateId, 'yandex_delivery_pickup:')) {
            return 'pickup';
        }

        return null;
    }

    /** @param array<string,mixed> $row */
    private function cancellationObserved(array $row): bool
    {
        $outcome = strtoupper((string) ($this->nullableString($row, 'terminal_outcome') ?? ''));
        if ('CANCELLED' === $outcome || 'CANCELED' === $outcome) {
            return true;
        }

        // A missed CANCELLED poll can leave only an intermediate RETURN_*
        // status in the latest row. The saved history is the durable evidence.
        $historyJson = $this->nullableString($row, 'polling_status_history');
        if (null === $historyJson) {
            return $this->returnLifecycleStatus($row);
        }
        $history = json_decode($historyJson, true);
        if (is_array($history)) {
            foreach ($history as $status) {
                if (is_string($status) && in_array(strtolower(trim($status)), [ 'cancelled', 'canceled' ], true)) {
                    return true;
                }
            }
        }

        return $this->returnLifecycleStatus($row);
    }

    /** @param array<string,mixed> $row */
    private function returnLifecycleStatus(array $row): bool
    {
        $status = strtolower((string) ($this->nullableString($row, 'logistics_status') ?? ''));

        return in_array(
            $status,
            [
                'sorting_center_return_preparing',
                'return_preparing',
                'return_transportation_started',
                'return_arrived_delivery',
                'return_ready_for_pickup',
                'return_returned',
                'sorting_center_return_returned',
                'returned',
            ],
            true,
        );
    }

    private function throwOnDatabaseError(string $operation): void
    {
        if ('' !== (string) $this->wpdb->last_error) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal fixed-label operation; never rendered.
            throw new RuntimeException('Could not ' . $operation . '.');
        }
    }
}
