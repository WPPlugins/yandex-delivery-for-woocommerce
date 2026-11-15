<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\Shipment\Status;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Yandex\Delivery\WooCommerce\Application\Shipment\Status\ShipmentStatusPollingAttempt;
use Yandex\Delivery\WooCommerce\Application\Shipment\Status\RecoverableShipmentStatusPollingStore;
use Yandex\Delivery\WooCommerce\Application\Shipment\Status\ShipmentStatusPollingStore;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\ShipmentKey;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\ProviderStatus;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\TableNames;

/**
 * The polling row is deliberately updated with compare-and-swap rather than a
 * blind upsert. Poll workers are allowed to overlap, so a stale worker must
 * merge its enrichment with the row it lost the race against.
 */
final class WpdbShipmentStatusPollingStore implements RecoverableShipmentStatusPollingStore
{
    /** @var \wpdb */
    private $wpdb;

    /** @var string */
    private $table;

    /** @param \wpdb $wpdb */
    public function __construct($wpdb, TableNames $tableNames)
    {
        $this->wpdb  = $wpdb;
        $this->table = $tableNames->shipmentStatusPolling();
    }

    public function find(string $shipmentKey): ?ShipmentStatusPollingAttempt
    {
        $key = $this->keyParts($shipmentKey);
        // Revalidate the identifier before binding it at the query boundary.
        $wpdb = $this->wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM %i WHERE site_id = %s AND order_id = %d AND shipping_item_id = %d LIMIT 1',
            TableNames::validatedIdentifier($this->table),
            $key['site_id'],
            $key['order_id'],
            $key['shipping_item_id'],
        ), ARRAY_A);

        return is_array($row) ? $this->hydrate($shipmentKey, $row) : null;
    }

    public function save(ShipmentStatusPollingAttempt $attempt): void
    {
        $key = $this->keyParts($attempt->getShipmentKey());
        $wanted = $attempt;

        // A duplicate-key race while inserting is handled by the next iteration.
        for ($tries = 0; $tries < 8; $tries++) {
            $current = $this->find($attempt->getShipmentKey());
            if (null === $current) {
                if ($this->insert($key, $wanted)) {
                    return;
                }
                continue;
            }

            // A snapshot from this exact row version may intentionally clear a
            // schedule (retryAt(), scheduleNextPoll(), terminal()). Merge only a
            // stale snapshot, where clearing could discard a concurrent update.
            $candidate = $current->getRowVersion() === $wanted->getRowVersion()
                ? $this->preserveTerminal($current, $wanted)
                : $this->merge($current, $wanted);
            if ($this->compareAndSwap($key, $current->getRowVersion(), $candidate)) {
                return;
            }
        }

        throw new RuntimeException('Could not persist shipment polling state after concurrent updates.');
    }

    /** @return string[] */
    public function recoverableShipmentKeys(string $siteId, DateTimeImmutable $now, int $limit): array
    {
        if ('' === trim($siteId) || 1 > $limit || 500 < $limit) {
            throw new RuntimeException('Shipment polling recovery input is invalid.');
        }
        $cutoff = $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $wpdb = $this->wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT site_id, order_id, shipping_item_id FROM %i
                WHERE site_id = %s
                    AND terminal = 0
                    AND (
                        (retry_at_utc IS NULL AND next_poll_at_utc IS NULL)
                        OR retry_at_utc <= %s
                        OR (retry_at_utc IS NULL AND next_poll_at_utc <= %s)
                    )
                ORDER BY id ASC
                LIMIT %d',
            TableNames::validatedIdentifier($this->table),
            $siteId,
            $cutoff,
            $cutoff,
            $limit,
        ), ARRAY_A);
        if (! is_array($rows)) {
            throw new RuntimeException('Could not load recoverable shipment polling rows.');
        }
        $keys = [];
        foreach ($rows as $row) {
            if (! is_array($row) || ! isset($row['site_id'], $row['order_id'], $row['shipping_item_id'])) {
                throw new RuntimeException('Shipment polling recovery row is invalid.');
            }
            $keys[] = (string) $row['site_id'] . ':' . (int) $row['order_id'] . ':' . (int) $row['shipping_item_id'];
        }

        return $keys;
    }

    /** @param array{site_id: string, order_id: int, shipping_item_id: int} $key */
    private function insert(array $key, ShipmentStatusPollingAttempt $attempt): bool
    {
        $now = gmdate('Y-m-d H:i:s');
        $data = $this->rowValues($attempt);
        $data = array_merge($key, $data, [ 'row_version' => 1, 'created_at_utc' => $now, 'updated_at_utc' => $now ]);
        $result = $this->wpdb->insert($this->table, $data);

        return false !== $result;
    }

    /** @param array{site_id: string, order_id: int, shipping_item_id: int} $key */
    private function compareAndSwap(array $key, int $expectedVersion, ShipmentStatusPollingAttempt $attempt): bool
    {
        $values = $this->rowValues($attempt);
        $values['updated_at_utc'] = gmdate('Y-m-d H:i:s');
        $values['row_version'] = $expectedVersion + 1;

        return 1 === (int) $this->wpdb->update(
            $this->table,
            $values,
            $key + ['row_version' => $expectedVersion],
            ['%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%d'],
            ['%s', '%d', '%d', '%d'],
        );
    }

    private function merge(
        ShipmentStatusPollingAttempt $current,
        ShipmentStatusPollingAttempt $wanted
    ): ShipmentStatusPollingAttempt {
        $terminal = $current->isTerminal() || $wanted->isTerminal();
        $outcome = $current->isTerminal() || ! $wanted->isTerminal()
            ? $this->firstValue($current->getTerminalOutcome(), $wanted->getTerminalOutcome())
            : $this->firstValue($wanted->getTerminalOutcome(), $current->getTerminalOutcome());

        return new ShipmentStatusPollingAttempt(
            $current->getShipmentKey(),
            $current->getOrderId(),
            max($current->getMaxRetries(), $wanted->getMaxRetries()),
            $this->firstValue($wanted->getTrackingNumber(), $current->getTrackingNumber()),
            $outcome,
            $terminal,
            max($current->getRetryCount(), $wanted->getRetryCount()),
            $terminal ? null : $this->later($current->getRetryAt(), $wanted->getRetryAt()),
            $terminal ? null : $this->later($current->getNextPollAt(), $wanted->getNextPollAt()),
            $current->getRowVersion(),
            ProviderStatus::mergeLists(
                $current->getTypedProviderStatusHistory(),
                $wanted->getTypedProviderStatusHistory(),
            ),
            $this->firstValue($wanted->getTrackingUrl(), $current->getTrackingUrl()),
        );
    }

    private function preserveTerminal(
        ShipmentStatusPollingAttempt $current,
        ShipmentStatusPollingAttempt $wanted
    ): ShipmentStatusPollingAttempt {
        return $current->isTerminal() && ! $wanted->isTerminal() ? $this->merge($current, $wanted) : $wanted;
    }

    /** @param array<string, mixed> $row */
    private function hydrate(string $shipmentKey, array $row): ShipmentStatusPollingAttempt
    {
        return new ShipmentStatusPollingAttempt(
            $shipmentKey,
            (string) $row['order_id'],
            (int) $row['max_retries'],
            $this->nullable($row, 'tracking'),
            $this->nullable($row, 'terminal_outcome'),
            ! empty($row['terminal']),
            (int) $row['retry_count'],
            $this->date($this->nullable($row, 'retry_at_utc')),
            $this->date($this->nullable($row, 'next_poll_at_utc')),
            isset($row['row_version']) ? (int) $row['row_version'] : 1,
            $this->decodeHistory($row),
            $this->nullable($row, 'tracking_url'),
        );
    }

    /** @return array<string, int|string|null> */
    private function rowValues(ShipmentStatusPollingAttempt $attempt): array
    {
        return [
            'tracking' => $attempt->getTrackingNumber(),
            'tracking_url' => $attempt->getTrackingUrl(),
            'terminal_outcome' => $attempt->getTerminalOutcome(),
            'terminal' => $attempt->isTerminal() ? 1 : 0,
            'retry_count' => $attempt->getRetryCount(),
            'max_retries' => $attempt->getMaxRetries(),
            'retry_at_utc' => $this->formatDate($attempt->getRetryAt()),
            'next_poll_at_utc' => $this->formatDate($attempt->getNextPollAt()),
            'status_history_json' => $this->encodeHistory($attempt->getProviderStatusHistory()),
        ];
    }

    /** @param array<string,mixed> $row
     * @return ProviderStatus[]
     */
    private function decodeHistory(array $row): array
    {
        if (! isset($row['status_history_json']) || '' === (string) $row['status_history_json']) {
            return [];
        }

        $decoded = json_decode((string) $row['status_history_json'], true);
        if (! is_array($decoded)) {
            return [];
        }

        try {
            return ProviderStatus::normalizeList($decoded);
        } catch (\InvalidArgumentException $exception) {
            return [];
        }
    }

    /** @param string[] $history */
    private function encodeHistory(array $history): string
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Canonical persistence JSON is helper-independent.
        $encoded = json_encode(array_values($history));
        if (! is_string($encoded)) {
            throw new RuntimeException('Could not persist shipment status history.');
        }

        return $encoded;
    }

    /** @return array{site_id: string, order_id: int, shipping_item_id: int} */
    private function keyParts(string $shipmentKey): array
    {
        try {
            $key = ShipmentKey::fromKey($shipmentKey);
        } catch (\InvalidArgumentException $exception) {
            throw new RuntimeException('Shipment polling key must contain site, order and shipping item identifiers.');
        }
        return [
            'site_id'          => $key->getSiteId(),
            'order_id'         => $key->getOrderId(),
            'shipping_item_id' => $key->getShippingItemId(),
        ];
    }

    /** @param array<string, mixed> $row */
    private function nullable(array $row, string $key): ?string
    {
        return isset($row[ $key ]) && '' !== (string) $row[ $key ] ? (string) $row[ $key ] : null;
    }

    private function date(?string $value): ?DateTimeImmutable
    {
        return null === $value ? null : new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }

    private function formatDate(?DateTimeImmutable $value): ?string
    {
        return null === $value ? null : $value->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private function firstValue(?string $first, ?string $second): ?string
    {
        return null !== $first && '' !== $first ? $first : $second;
    }

    private function later(?DateTimeImmutable $first, ?DateTimeImmutable $second): ?DateTimeImmutable
    {
        if (null === $first || (null !== $second && $second > $first)) {
            return $second;
        }

        return $first;
    }
}
