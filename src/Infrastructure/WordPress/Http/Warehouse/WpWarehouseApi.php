<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\Warehouse;

use JsonException;
use stdClass;
use Throwable;
use Yandex\Delivery\WooCommerce\Domain\Model\Warehouse;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\DeliveryApiErrorMapper;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\HttpRequest;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\HttpTransport;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\WpHttpTransport;
use Yandex\Delivery\WooCommerce\Ports\ErrorLogger;
use Yandex\Delivery\WooCommerce\Ports\WarehouseApi;
use Yandex\Delivery\WooCommerce\Security\Contour\ContourRegistry;
use Yandex\Delivery\WooCommerce\Security\Input\DeliveryToken;
use Yandex\Delivery\WooCommerce\Security\Input\PlainTextIdentifier;

/** Warehouse API adapter using the contour registry as its only base-URL source. */
final class WpWarehouseApi implements WarehouseApi
{
    private const ENDPOINT = '/warehouses/list';
    private const CREATE_ENDPOINT = '/warehouses/create';

    /** @var ContourRegistry */
    private $contours;
    /** @var string */
    private $contour;
    /** @var string */
    private $token;
    /** @var HttpTransport */
    private $transport;
    /** @var int */
    private $timeout;
    /** @var ErrorLogger|null */
    private $logger;

    public function __construct(
        ContourRegistry $contours,
        string $contour,
        string $token,
        ?HttpTransport $transport = null,
        int $timeout = 20,
        ?ErrorLogger $logger = null
    ) {
        $rawToken = $token;
        $token = '';
        if (! DeliveryToken::isValid($rawToken) || 0 >= $timeout) {
            throw new \InvalidArgumentException('Warehouse API token and timeout are required.');
        }

        $this->contours  = $contours;
        $this->contour   = $contour;
        $this->token     = $rawToken;
        $this->transport = $transport ?? new WpHttpTransport($logger);
        $this->timeout   = $timeout;
        $this->logger    = $logger;
    }

    /** @return Warehouse[] */
    public function listWarehouses(?string $merchantId = null): array
    {
        if (null !== $merchantId && '' !== trim($merchantId) && ! PlainTextIdentifier::isValid($merchantId)) {
            throw new \InvalidArgumentException('Warehouse merchant ID is invalid.');
        }
        $merchantId = null === $merchantId ? null : trim($merchantId);
        $filter = new stdClass();
        if (null !== $merchantId && '' !== $merchantId) {
            $filter->merchant_id = $merchantId;
        }
        $merchantId = null;

        try {
            $body = json_encode([ 'filter' => $filter ], JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::transport(self::ENDPOINT, 'invalid_payload');
        }
        $filter = null;

        $request = new HttpRequest(
            'POST',
            rtrim($this->contours->get($this->contour)->getBaseUrl(), '/') . self::ENDPOINT,
            [
                'Authorization' => 'Bearer ' . $this->token,
                'Content-Type'  => 'application/json',
                'Accept'         => 'application/json',
            ],
            $body,
            $this->timeout,
        );
        $body = '';

        $response = $this->transport->request($request);
        if (200 > $response->getStatusCode() || 299 < $response->getStatusCode()) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::http(self::ENDPOINT, $response->getStatusCode());
        }

        return $this->mapWarehouses($response->getBody());
    }

    /**
     * Sends one create operation. A transport failure is intentionally allowed
     * to remain ambiguous; this adapter never retries it automatically.
     */
    public function createWarehouse(CreateWarehouseRequest $request): Warehouse
    {
        try {
            $body = json_encode($request->toPayload(), JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::transport(self::CREATE_ENDPOINT, 'invalid_payload');
        }

        $response = $this->transport->request(
            new HttpRequest(
                'POST',
                rtrim($this->contours->get($this->contour)->getBaseUrl(), '/') . self::CREATE_ENDPOINT,
                [
                    'Authorization' => 'Bearer ' . $this->token,
                    'Content-Type'  => 'application/json',
                    'Accept'         => 'application/json',
                ],
                $body,
                $this->timeout,
            ),
        );
        $body = '';
        if (200 > $response->getStatusCode() || 299 < $response->getStatusCode()) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::http(self::CREATE_ENDPOINT, $response->getStatusCode());
        }

        return $this->createdWarehouse($response->getBody(), $request);
    }

    /**
     * Checks the documented list evidence before a caller can explicitly retry.
     * It only lists by merchant and matches the retained client ID exactly.
     */
    public function reconcileWarehouseCreation(CreateWarehouseRequest $request): ?Warehouse
    {
        foreach ($this->listWarehouses($request->getMerchantId()) as $warehouse) {
            if (
                $request->getMerchantId() === $warehouse->getMerchantId()
                && $request->getClientWarehouseId() === $warehouse->getClientWarehouseId()
            ) {
                return $warehouse;
            }
        }

        return null;
    }

    /** @return Warehouse[] */
    private function mapWarehouses(string $body): array
    {
        try {
            $payload = json_decode($body, false, 512, JSON_BIGINT_AS_STRING | JSON_THROW_ON_ERROR);
        } catch (Throwable $exception) {
            $this->report('provider_response.invalid_warehouse_list', 'warehouse_list', $exception);
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::transport(self::ENDPOINT, 'invalid_payload');
        }

        if (
            ! $payload instanceof stdClass
            || ! property_exists($payload, 'warehouses')
            || ! is_array($payload->warehouses)
        ) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::transport(self::ENDPOINT, 'invalid_payload');
        }

        $warehouses = [];
        foreach ($payload->warehouses as $wireWarehouse) {
            $warehouses[] = $this->mapWarehouse($wireWarehouse);
        }

        return $warehouses;
    }

    /** @param mixed $wireWarehouse */
    private function mapWarehouse($wireWarehouse): Warehouse
    {
        if (! $wireWarehouse instanceof stdClass) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::transport(self::ENDPOINT, 'invalid_payload');
        }

        $stationId = $this->requiredString($wireWarehouse, 'station_id');
        $clientWarehouseId = $this->optionalString($wireWarehouse, 'client_warehouse_id');
        $name = $this->optionalString($wireWarehouse, 'name');
        if (null === $name || '' === trim($name)) {
            $name = null !== $clientWarehouseId && '' !== trim($clientWarehouseId)
                ? $clientWarehouseId
                : $stationId;
        }
        $location  = $this->optionalObject($wireWarehouse, 'location');
        $geo       = $this->optionalGeo($wireWarehouse, 'coordinates');
        if (null !== $location) {
            $locationGeo = $this->optionalGeo($location, 'coordinates');
            if (null === $geo) {
                $geo = $locationGeo;
            }
        }

        return Warehouse::imported(
            $stationId,
            $clientWarehouseId,
            $this->optionalString($wireWarehouse, 'merchant_id'),
            $name,
            null === $location ? null : $this->optionalAddress($location),
            $geo,
            $this->optionalContact($wireWarehouse),
        );
    }

    private function requiredString(stdClass $payload, string $key): string
    {
        $value = $this->optionalString($payload, $key);
        if (null === $value || '' === $value) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::transport(self::ENDPOINT, 'invalid_payload');
        }

        return $value;
    }

    private function optionalString(stdClass $payload, string $key): ?string
    {
        if (! property_exists($payload, $key) || null === $payload->{$key}) {
            return null;
        }
        if (! is_string($payload->{$key})) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::transport(self::ENDPOINT, 'invalid_payload');
        }

        return $payload->{$key};
    }

    private function optionalObject(stdClass $payload, string $key): ?stdClass
    {
        if (! property_exists($payload, $key) || null === $payload->{$key}) {
            return null;
        }
        if (! $payload->{$key} instanceof stdClass) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::transport(self::ENDPOINT, 'invalid_payload');
        }

        return $payload->{$key};
    }

    /** @return array<string, mixed>|null */
    private function optionalAddress(stdClass $location): ?array
    {
        $address = $this->optionalObject($location, 'address');
        if (null === $address) {
            return null;
        }

        $normalized = [];
        foreach (
            [
                'city',
                'country',
                'region',
                'street',
                'house',
                'building',
                'apartment',
                'floor',
                'entrance',
                'door_code',
                'postal_code',
            ] as $key
        ) {
            $value = $this->optionalString($address, $key);
            if (null !== $value) {
                $normalized[ $key ] = $value;
            }
        }
        $comment = $this->optionalString($location, 'comment');
        if (null !== $comment) {
            $normalized['comment'] = $comment;
        }
        if (property_exists($address, 'geo_id') && null !== $address->geo_id) {
            if (! is_int($address->geo_id)) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
                throw DeliveryApiErrorMapper::transport(self::ENDPOINT, 'invalid_payload');
            }
            $normalized['geo_id'] = $address->geo_id;
        }

        return $normalized;
    }

    /** @return array{latitude: float, longitude: float}|null */
    private function optionalGeo(stdClass $payload, string $key): ?array
    {
        $geo = $this->optionalObject($payload, $key);
        if (null === $geo) {
            return null;
        }
        if (
            ! property_exists($geo, 'latitude')
            || ! property_exists($geo, 'longitude')
            || ! is_numeric($geo->latitude)
            || ! is_numeric($geo->longitude)
        ) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::transport(self::ENDPOINT, 'invalid_payload');
        }

        $latitude  = (float) $geo->latitude;
        $longitude = (float) $geo->longitude;
        if (
            is_infinite($latitude)
            || is_nan($latitude)
            || is_infinite($longitude)
            || is_nan($longitude)
            || -90 > $latitude
            || 90 < $latitude
            || -180 > $longitude
            || 180 < $longitude
        ) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::transport(self::ENDPOINT, 'invalid_payload');
        }

        return [ 'latitude' => $latitude, 'longitude' => $longitude ];
    }

    /** @return array<string, string>|null */
    private function optionalContact(stdClass $warehouse): ?array
    {
        $contact = $this->optionalObject($warehouse, 'contact');
        if (null === $contact) {
            return null;
        }

        $normalized = [];
        foreach ([ 'first_name', 'last_name', 'patronymic', 'phone', 'email' ] as $key) {
            $value = $this->optionalString($contact, $key);
            if (null !== $value) {
                $normalized[ $key ] = $value;
            }
        }

        return $normalized;
    }

    private function createdWarehouse(string $body, CreateWarehouseRequest $request): Warehouse
    {
        try {
            $payload = json_decode($body, false, 512, JSON_BIGINT_AS_STRING | JSON_THROW_ON_ERROR);
        } catch (Throwable $exception) {
            $this->report('provider_response.invalid_warehouse_create', 'warehouse_create', $exception);
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::transport(self::CREATE_ENDPOINT, 'invalid_payload');
        }

        if (
            ! $payload instanceof stdClass
            || ! property_exists($payload, 'station_id')
            || ! is_string($payload->station_id)
            || '' === $payload->station_id
        ) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::transport(self::CREATE_ENDPOINT, 'invalid_payload');
        }

        return Warehouse::imported(
            $payload->station_id,
            $request->getClientWarehouseId(),
            $request->getMerchantId(),
            $request->getName(),
            array_merge($request->getAddress(), [ 'comment' => $request->getComment() ]),
            [ 'latitude' => $request->getLatitude(), 'longitude' => $request->getLongitude() ],
            $request->getContact(),
        );
    }

    private function report(string $code, string $operation, Throwable $failure): void
    {
        if (null === $this->logger) {
            return;
        }
        try {
            $this->logger->error($code, [
                'component'    => 'provider_response',
                'operation'    => $operation,
                'failure_type' => get_class($failure),
            ]);
        } catch (Throwable $loggingFailure) {
        }
    }
}
