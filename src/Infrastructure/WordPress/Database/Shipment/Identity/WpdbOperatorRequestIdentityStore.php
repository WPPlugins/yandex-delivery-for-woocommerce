<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\Shipment\Identity;

use RuntimeException;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\ShipmentKey;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\Shipment\Input\WpdbShipmentInputStore;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\TableNames;

/** Atomic request-identity claim backed by shipment_inputs' unique shipment key. */
final class WpdbOperatorRequestIdentityStore
{
    /** @var \wpdb */ private $wpdb;
    /** @var string */ private $optionsTable;

    /** @param \wpdb|WpdbShipmentInputStore $wpdbOrInputs WordPress connection or its sealed input store. */
    public function __construct($wpdbOrInputs, ?TableNames $tables = null)
    {
        if ($wpdbOrInputs instanceof WpdbShipmentInputStore) {
            $this->wpdb = $wpdbOrInputs->connection();
            $this->optionsTable = (string) $this->wpdb->options;
            return;
        }
        if (null === $tables) {
            throw new \InvalidArgumentException('Table names are required for a wpdb identity store.');
        }
        $this->wpdb = $wpdbOrInputs;
        $this->optionsTable = (string) $this->wpdb->options;
    }

    public function find(ShipmentKey $shipmentKey): ?string
    {
        $wpdb = $this->wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT option_value FROM %i WHERE option_name = %s LIMIT 1",
            TableNames::validatedIdentifier($this->optionsTable),
            $this->optionName($shipmentKey),
        ), defined('ARRAY_A') ? ARRAY_A : 'ARRAY_A');
        $this->assertDatabase('load operator request identity');
        if (null === $row) {
            return null;
        }
        if (! is_array($row) || ! isset($row['option_value']) || '' === trim((string) $row['option_value'])) {
            throw new RuntimeException('Persisted operator request identity is malformed.');
        }
        return (string) $row['option_value'];
    }

    /** Atomically insert a correlation id once, then read the authoritative winner. */
    public function claim(ShipmentKey $shipmentKey, string $candidate): string
    {
        $wpdb = $this->wpdb;
        if ('' === trim($candidate)) {
            throw new RuntimeException('Operator request identity is required.');
        }
        $affectedRows = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            TableNames::validatedIdentifier($this->optionsTable),
            $this->optionName($shipmentKey),
            $candidate,
        ));
        if (false === $affectedRows) {
            $this->assertDatabase('claim operator request identity');
            throw new RuntimeException('Could not claim operator request identity.');
        }
        $this->assertDatabase('claim operator request identity');
        $winner = $this->find($shipmentKey);
        if (null === $winner) {
            throw new RuntimeException('Persisted operator request identity is missing.');
        }
        return $winner;
    }

    private function optionName(ShipmentKey $key): string
    {
        return '_ydwc_operator_request_' . hash('sha256', $key->toKey());
    }
    private function assertDatabase(string $operation): void
    {
        if ('' !== (string) $this->wpdb->last_error) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception data is internal; presentation adapters escape output.
            throw new RuntimeException("Could not {$operation}.");
        }
    }
}
