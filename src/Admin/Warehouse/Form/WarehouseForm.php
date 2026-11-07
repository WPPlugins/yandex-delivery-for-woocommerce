<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Warehouse\Form;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Domain\Model\Warehouse;

/**
 * Normalized data accepted by the warehouse create and edit screens.
 *
 * This object deliberately has no WordPress dependencies: callers can use it
 * for regular form posts as well as REST requests.
 */
final class WarehouseForm
{
    /** @var string */
    private $platformStationId;
    /** @var string */
    private $name;
    /** @var array<string, string>|null */
    private $address;
    /** @var array{latitude: float, longitude: float}|null */
    private $geo;
    /** @var array<string, string>|null */
    private $contact;
    /** @var bool */
    private $active;
    /** @var bool */
    private $isDefault;
    /** @var int */
    private $sort;
    /** @var string|null */
    private $dropoffPointId;

    /**
     * @param array<string, mixed> $values
     */
    public static function fromArray(array $values, ?Warehouse $existing = null): self
    {
        self::assertApiFieldsAreNotChanged($values, $existing);

        $platformStationId = self::requiredString($values, 'platform_station_id');
        $name              = self::requiredString($values, 'name');
        $address           = self::normalizeStringMap($values['address'] ?? null, 'address');
        $geo               = self::normalizeGeo($values);
        $contact           = self::normalizeContact($values['contact'] ?? null);
        $active            = self::normalizeBool($values['active'] ?? true, 'active');
        $isDefault         = self::normalizeBool($values['is_default'] ?? false, 'is_default');
        $sort              = self::normalizeInteger($values['sort'] ?? 0, 'sort');
        $dropoffPointId    = self::optionalString($values['dropoff_point_id'] ?? null, 'dropoff_point_id');

        return new self(
            $platformStationId,
            $name,
            $address,
            $geo,
            $contact,
            $active,
            $isDefault,
            $sort,
            $dropoffPointId,
        );
    }

    /**
     * Alias for controllers that deal with request payloads.
     *
     * @param array<string, mixed> $values
     */
    public static function fromRequest(array $values, ?Warehouse $existing = null): self
    {
        return self::fromArray($values, $existing);
    }

    /**
     * @param array<string, string>|null $address
     * @param array{latitude: float, longitude: float}|null $geo
     * @param array<string, string>|null $contact
     */
    private function __construct(
        string $platformStationId,
        string $name,
        ?array $address,
        ?array $geo,
        ?array $contact,
        bool $active,
        bool $isDefault,
        int $sort,
        ?string $dropoffPointId
    ) {
        $this->platformStationId = $platformStationId;
        $this->name              = $name;
        $this->address           = $address;
        $this->geo               = $geo;
        $this->contact           = $contact;
        $this->active            = $active;
        $this->isDefault         = $isDefault;
        $this->sort              = $sort;
        $this->dropoffPointId    = $dropoffPointId;
    }

    public function getPlatformStationId(): string
    {
        return $this->platformStationId;
    }
    public function getName(): string
    {
        return $this->name;
    }
    /** @return array<string, string>|null */
    public function getAddress(): ?array
    {
        return $this->address;
    }
    /** @return array{latitude: float, longitude: float}|null */
    public function getGeo(): ?array
    {
        return $this->geo;
    }
    /** @return array<string, string>|null */
    public function getContact(): ?array
    {
        return $this->contact;
    }
    public function isActive(): bool
    {
        return $this->active;
    }
    public function isDefault(): bool
    {
        return $this->isDefault;
    }
    public function getSort(): int
    {
        return $this->sort;
    }
    public function getDropoffPointId(): ?string
    {
        return $this->dropoffPointId;
    }

    /**
     * @param array<string, mixed> $values
     */
    private static function assertApiFieldsAreNotChanged(array $values, ?Warehouse $existing): void
    {
        if (null === $existing || Warehouse::PROVENANCE_API !== $existing->getProvenance()) {
            return;
        }

        $protected = [
            'platform_station_id' => $existing->getPlatformStationId(),
            'client_warehouse_id' => $existing->getClientWarehouseId(),
            'merchant_id'         => $existing->getMerchantId(),
            'name'                => $existing->getName(),
            'address'             => $existing->getAddress(),
            'geo'                 => $existing->getGeo(),
            'contact'             => $existing->getContact(),
            'provenance'          => $existing->getProvenance(),
        ];

        foreach ($protected as $field => $currentValue) {
            if (array_key_exists($field, $values) && $values[ $field ] !== $currentValue) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception data is internal; presentation adapters escape output.
                throw new InvalidArgumentException(sprintf('The API-owned field "%s" is read-only.', $field));
            }
        }
    }

    /**
     * @param array<string, mixed> $values
     */
    private static function requiredString(array $values, string $field): string
    {
        if (! array_key_exists($field, $values)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception data is internal; presentation adapters escape output.
            throw new InvalidArgumentException(sprintf('The "%s" field is required.', $field));
        }

        $value = self::optionalString($values[ $field ], $field);
        if (null === $value) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception data is internal; presentation adapters escape output.
            throw new InvalidArgumentException(sprintf('The "%s" field is required.', $field));
        }

        return $value;
    }

    /** @param mixed $value */
    private static function optionalString($value, string $field): ?string
    {
        if (null === $value) {
            return null;
        }
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception data is internal; presentation adapters escape output.
            throw new InvalidArgumentException(sprintf('The "%s" field must be a scalar value.', $field));
        }

        $value = trim((string) $value);

        return '' === $value ? null : $value;
    }

    /**
     * @param mixed $value
     * @return array<string, string>|null
     */
    private static function normalizeStringMap($value, string $field): ?array
    {
        if (null === $value || [] === $value) {
            return null;
        }
        if (! is_array($value) || array_values($value) === $value) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception data is internal; presentation adapters escape output.
            throw new InvalidArgumentException(sprintf('The "%s" field must be an associative array.', $field));
        }

        $normalized = [];
        foreach ($value as $key => $item) {
            if (! is_string($key) || '' === trim($key)) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception data is internal; presentation adapters escape output.
                throw new InvalidArgumentException(sprintf('The "%s" field has an invalid key.', $field));
            }
            $item = self::optionalString($item, $field . '.' . $key);
            if (null !== $item) {
                $normalized[ trim($key) ] = $item;
            }
        }

        return [] === $normalized ? null : $normalized;
    }

    /**
     * @param array<string, mixed> $values
     * @return array{latitude: float, longitude: float}|null
     */
    private static function normalizeGeo(array $values): ?array
    {
        $geo = $values['geo'] ?? null;
        if (null !== $geo && ! is_array($geo)) {
            throw new InvalidArgumentException('The "geo" field must be an array.');
        }

        $latitude  = $geo['latitude'] ?? $values['latitude'] ?? null;
        $longitude = $geo['longitude'] ?? $values['longitude'] ?? null;
        if (null === $latitude && null === $longitude) {
            return null;
        }
        if (null === $latitude || null === $longitude) {
            throw new InvalidArgumentException('Both latitude and longitude are required.');
        }

        $latitude  = self::coordinate($latitude, 'latitude', -90.0, 90.0);
        $longitude = self::coordinate($longitude, 'longitude', -180.0, 180.0);

        return [ 'latitude' => $latitude, 'longitude' => $longitude ];
    }

    /** @param mixed $value */
    private static function coordinate($value, string $field, float $minimum, float $maximum): float
    {
        if (is_string($value)) {
            $value = str_replace(',', '.', trim($value));
        }
        if (! is_numeric($value)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception data is internal; presentation adapters escape output.
            throw new InvalidArgumentException(sprintf('The "%s" field must be a coordinate.', $field));
        }

        $value = (float) $value;
        if (! is_finite($value) || $value < $minimum || $value > $maximum) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception data is internal; presentation adapters escape output.
            throw new InvalidArgumentException(sprintf('The "%s" field is out of range.', $field));
        }

        return $value;
    }

    /**
     * @param mixed $value
     * @return array<string, string>|null
     */
    private static function normalizeContact($value): ?array
    {
        $contact = self::normalizeStringMap($value, 'contact');
        if (null === $contact) {
            return null;
        }

        if (isset($contact['email'])) {
            $contact['email'] = strtolower($contact['email']);
            if (false === filter_var($contact['email'], FILTER_VALIDATE_EMAIL)) {
                throw new InvalidArgumentException('The contact email is invalid.');
            }
        }
        if (isset($contact['phone'])) {
            $phone = preg_replace('/[\s\-()]/', '', $contact['phone']);
            if (null === $phone || ! preg_match('/^\+?[0-9]{7,15}$/', $phone)) {
                throw new InvalidArgumentException('The contact phone is invalid.');
            }
            $contact['phone'] = $phone;
        }

        return $contact;
    }

    /** @param mixed $value */
    private static function normalizeBool($value, string $field): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (1 === $value || '1' === $value || 'true' === $value || 'on' === $value) {
            return true;
        }
        if (
            0 === $value || '0' === $value || 'false' === $value || 'off' === $value || '' === $value || null === $value
        ) {
            return false;
        }

        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception data is internal; presentation adapters escape output.
        throw new InvalidArgumentException(sprintf('The "%s" field must be boolean.', $field));
    }

    /** @param mixed $value */
    private static function normalizeInteger($value, string $field): int
    {
        if (is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', $value))) {
            return (int) $value;
        }

        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception data is internal; presentation adapters escape output.
        throw new InvalidArgumentException(sprintf('The "%s" field must be an integer.', $field));
    }
}
