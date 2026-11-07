<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\Warehouse;

use InvalidArgumentException;

/** Immutable, validated input for one warehouse-create attempt. */
final class CreateWarehouseRequest
{
    private const ADDRESS_FIELDS = [
        'city', 'country', 'region', 'street', 'house', 'building', 'apartment',
        'floor', 'entrance', 'door_code', 'postal_code',
    ];
    private const CONTACT_FIELDS = [ 'first_name', 'last_name', 'patronymic', 'phone', 'email' ];

    /** @var string */ private $clientWarehouseId;
    /** @var string|null */ private $merchantId;
    /** @var string */ private $name;
    /** @var float */ private $latitude;
    /** @var float */ private $longitude;
    /** @var string */ private $comment;
    /** @var array<string, string|int> */ private $address;
    /** @var array<string, string> */ private $contact;

    /** @param array<string, mixed> $params Already unslashed POST or decoded REST data. */
    public static function fromRequest(array $params): self
    {
        $location = $params['location'] ?? null;
        if (! is_array($location) || ! is_array($location['coordinates'] ?? null)) {
            throw new InvalidArgumentException('Warehouse create location is invalid.');
        }
        $coordinates = $location['coordinates'];
        $address = self::requestStrings($location['address'] ?? null, self::ADDRESS_FIELDS, ['geo_id']);
        $geoId = $location['address']['geo_id'] ?? null;
        if (! is_int($geoId) || 0 >= $geoId) {
            throw new InvalidArgumentException('Warehouse create geo ID is invalid.');
        }
        $address['geo_id'] = $geoId;
        $contact = self::requestStrings($params['contact'] ?? null, self::CONTACT_FIELDS);
        // Validate before cleanup, so malformed email syntax cannot become a different valid address.
        $email = $params['contact']['email'];
        if ('' !== trim($email) && false === filter_var(trim($email), FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Warehouse create email is invalid.');
        }
        $contact['email'] = sanitize_email(trim($email));
        if (trim($email) !== $contact['email']) {
            throw new InvalidArgumentException('Warehouse create email cannot be changed by cleanup.');
        }
        $contact['phone'] = (string) preg_replace('/[\s\-()]/', '', $contact['phone']);

        return new self(
            self::requestIdentifier($params['client_warehouse_id'] ?? null),
            isset($params['merchant_id']) ? self::requestIdentifier($params['merchant_id']) : null,
            self::requestText($params['name'] ?? null),
            self::requestCoordinate($coordinates['latitude'] ?? null),
            self::requestCoordinate($coordinates['longitude'] ?? null),
            self::requestText($location['comment'] ?? ''),
            $address,
            $contact,
        );
    }

    /**
     * @param array<string, mixed>      $address
     * @param array<string, mixed>      $contact
     */
    public function __construct(
        string $clientWarehouseId,
        ?string $merchantId,
        string $name,
        float $latitude,
        float $longitude,
        string $comment,
        array $address,
        array $contact
    ) {
        if ('' === trim($clientWarehouseId) || '' === trim($name) || ! self::validCoordinates($latitude, $longitude)) {
            throw new InvalidArgumentException('Warehouse create identifiers, name and coordinates are required.');
        }
        $this->assertAddress($address);
        $this->assertContact($contact);
        /** @var array<string, string|int> $address */
        /** @var array<string, string> $contact */

        $this->clientWarehouseId = $clientWarehouseId;
        $merchantId = null === $merchantId ? '' : trim($merchantId);
        $this->merchantId        = '' === $merchantId ? null : $merchantId;
        $this->name              = $name;
        $this->latitude          = $latitude;
        $this->longitude         = $longitude;
        $this->comment           = $comment;
        $this->address           = $address;
        $this->contact           = $contact;
    }

    public function getClientWarehouseId(): string
    {
        return $this->clientWarehouseId;
    }
    public function getMerchantId(): ?string
    {
        return $this->merchantId;
    }
    public function getName(): string
    {
        return $this->name;
    }
    public function getLatitude(): float
    {
        return $this->latitude;
    }
    public function getLongitude(): float
    {
        return $this->longitude;
    }
    public function getComment(): string
    {
        return $this->comment;
    }
    /** @return array<string, string|int> */
    public function getAddress(): array
    {
        return $this->address;
    }
    /** @return array<string, string> */
    public function getContact(): array
    {
        return $this->contact;
    }

    /** @return array<string, mixed> */
    public function toPayload(): array
    {
        $payload = [
            'client_warehouse_id' => $this->clientWarehouseId,
            'merchant_id'         => $this->merchantId,
            'name'                => $this->name,
            'location'            => [
                'coordinates' => [ 'latitude' => $this->latitude, 'longitude' => $this->longitude ],
                'comment'     => $this->comment,
                'address'     => $this->address,
            ],
            'contact'             => $this->contact,
        ];
        if (null === $this->merchantId) {
            unset($payload['merchant_id']);
        }

        return $payload;
    }

    private static function validCoordinates(float $latitude, float $longitude): bool
    {
        return ! is_infinite($latitude) && ! is_nan($latitude) && ! is_infinite($longitude) && ! is_nan($longitude)
            && -90 <= $latitude && 90 >= $latitude && -180 <= $longitude && 180 >= $longitude;
    }

    /** @param array<string, mixed> $address */
    private function assertAddress(array $address): void
    {
        foreach (self::ADDRESS_FIELDS as $field) {
            if (! array_key_exists($field, $address) || ! is_string($address[ $field ])) {
                throw new InvalidArgumentException('Warehouse create address is incomplete.');
            }
        }
        if (! array_key_exists('geo_id', $address) || ! is_int($address['geo_id'])) {
            throw new InvalidArgumentException('Warehouse create geo ID is invalid.');
        }
    }

    /** @param array<string, mixed> $contact */
    private function assertContact(array $contact): void
    {
        foreach (self::CONTACT_FIELDS as $field) {
            if (! array_key_exists($field, $contact) || ! is_string($contact[ $field ])) {
                throw new InvalidArgumentException('Warehouse create contact is incomplete.');
            }
        }
        if (
            ('' !== $contact['email'] && false === filter_var($contact['email'], FILTER_VALIDATE_EMAIL))
            || ('' !== $contact['phone'] && 1 !== preg_match('/^\+?[0-9]{7,15}$/D', $contact['phone']))
        ) {
            throw new InvalidArgumentException('Warehouse create contact format is invalid.');
        }
    }

    /** @param mixed $value */
    private static function requestText($value): string
    {
        if (! is_string($value)) {
            throw new InvalidArgumentException('Warehouse create text must be a string.');
        }

        return sanitize_text_field($value);
    }

    /** @param mixed $value */
    private static function requestIdentifier($value): string
    {
        if (! is_string($value) || 191 < strlen($value) || trim($value) !== self::requestText($value)) {
            throw new InvalidArgumentException('Warehouse create identifier is invalid.');
        }

        return trim($value);
    }

    /** @param mixed $value */
    private static function requestCoordinate($value): float
    {
        if ((! is_int($value) && ! is_float($value) && ! is_string($value)) || ! is_numeric($value)) {
            throw new InvalidArgumentException('Warehouse create coordinate must be numeric.');
        }

        return (float) $value;
    }

    /**
     * @param mixed $values
     * @param string[] $fields
     * @param string[] $extraFields
     * @return array<string, string>
     */
    private static function requestStrings($values, array $fields, array $extraFields = []): array
    {
        if (! is_array($values) || [] !== array_diff(array_keys($values), array_merge($fields, $extraFields))) {
            throw new InvalidArgumentException('Warehouse create fields are invalid.');
        }
        $cleaned = [];
        foreach ($fields as $field) {
            $cleaned[$field] = self::requestText($values[$field] ?? null);
        }

        return $cleaned;
    }
}
