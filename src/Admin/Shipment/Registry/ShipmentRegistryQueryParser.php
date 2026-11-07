<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Shipment\Registry;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/** Converts a native admin GET query into the bounded read-model contract. */
final class ShipmentRegistryQueryParser
{
    /** @param array<string,mixed> $query */
    public function parse(array $query): ShipmentRegistryFilters
    {
        return new ShipmentRegistryFilters(
            $this->integer($query, 'paged', 1),
            $this->integer($query, 'per_page', ShipmentRegistryFilters::DEFAULT_PAGE_SIZE),
            $this->optionalInteger($query, 'order_id'),
            $this->optionalString($query, 'request_id'),
            $this->choice($query, 'request_id_match', ShipmentRegistryFilters::MATCH_EXACT),
            $this->optionalString($query, 'shipment_state'),
            $this->optionalString($query, 'logistics_status'),
            $this->choice($query, 'logistics_status_match', ShipmentRegistryFilters::MATCH_EXACT),
            $this->choice($query, 'error_presence', ShipmentRegistryFilters::ERROR_ANY),
            $this->date($query, 'updated_from', false),
            $this->date($query, 'updated_to', true),
            null,
            $this->optionalString($query, 'category'),
        );
    }

    /** @param array<string,mixed> $query */
    private function integer(array $query, string $key, int $default): int
    {
        if (! array_key_exists($key, $query) || '' === $query[ $key ]) {
            return $default;
        }
        $value = $query[ $key ];
        if (is_int($value) && 0 < $value) {
            return $value;
        }
        if (! is_string($value) || 1 !== preg_match('/^[1-9][0-9]*$/D', $value)) {
            throw new InvalidArgumentException('Shipment registry integer query is invalid.');
        }

        return (int) $value;
    }

    /** @param array<string,mixed> $query */
    private function optionalInteger(array $query, string $key): ?int
    {
        return ! array_key_exists($key, $query) || '' === $query[ $key ]
            ? null
            : $this->integer($query, $key, 1);
    }

    /** @param array<string,mixed> $query */
    private function optionalString(array $query, string $key): ?string
    {
        if (! array_key_exists($key, $query) || '' === $query[ $key ]) {
            return null;
        }
        if (! is_string($query[ $key ])) {
            throw new InvalidArgumentException('Shipment registry text query is invalid.');
        }

        return $query[ $key ];
    }

    /** @param array<string,mixed> $query */
    private function choice(array $query, string $key, string $default): string
    {
        if (! array_key_exists($key, $query) || '' === $query[ $key ]) {
            return $default;
        }
        if (! is_string($query[ $key ])) {
            throw new InvalidArgumentException('Shipment registry choice query is invalid.');
        }

        return $query[ $key ];
    }

    /** @param array<string,mixed> $query */
    private function date(array $query, string $key, bool $endOfDay): ?DateTimeImmutable
    {
        $value = $this->optionalString($query, $key);
        if (null === $value) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();
        if (
            false === $date
            || (is_array($errors) && (0 < $errors['warning_count'] || 0 < $errors['error_count']))
            || $date->format('Y-m-d') !== $value
        ) {
            throw new InvalidArgumentException('Shipment registry date query is invalid.');
        }

        return $endOfDay ? $date->setTime(23, 59, 59) : $date;
    }
}
