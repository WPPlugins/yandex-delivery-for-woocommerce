<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\CourierPickup;

use JsonException;
use stdClass;
use Throwable;
use Yandex\Delivery\WooCommerce\Domain\Dto\CourierPickup\CourierPickup;
use Yandex\Delivery\WooCommerce\Domain\Dto\CourierPickup\CreatedPickup;
use Yandex\Delivery\WooCommerce\Domain\Dto\CourierPickup\CreatePickupRequest;
use Yandex\Delivery\WooCommerce\Domain\Dto\CourierPickup\PickupOption;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\DeliveryApiConfiguration;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\DeliveryApiErrorMapper;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\HttpRequest;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\HttpResponse;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\HttpTransport;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\WpHttpTransport;
use Yandex\Delivery\WooCommerce\Ports\CourierPickupApi;

/** HTTP implementation of the official courier pickup endpoints. */
final class WpHttpCourierPickupApi implements CourierPickupApi
{
    private const ENDPOINT_OPTIONS        = '/pickups/pickup-options';
    private const ENDPOINT_CREATE         = '/pickups/create';
    private const ENDPOINT_CANCEL         = '/pickups/cancel';
    private const ENDPOINT_SCHEDULED_LIST = '/pickups/scheduled/list';
    private const ENDPOINT_RETRIEVE       = '/pickups/retrieve';

    /** @var DeliveryApiConfiguration */
    private $configuration;
    /** @var HttpTransport */
    private $transport;

    public function __construct(DeliveryApiConfiguration $configuration, ?HttpTransport $transport = null)
    {
        $this->configuration = $configuration;
        $this->transport     = $transport ?? new WpHttpTransport();
    }

    /** @return PickupOption[] */
    public function getPickupOptions(string $stationId): array
    {
        $this->requiredIdentifier($stationId, 'Station ID is required.');
        $payload = $this->post(self::ENDPOINT_OPTIONS, [ 'station_id' => $stationId ]);
        $options = $this->requiredArray($payload, 'pickup_options', self::ENDPOINT_OPTIONS);
        $result  = [];
        foreach ($options as $option) {
            $option = $this->requiredObject($option, self::ENDPOINT_OPTIONS);
            $date = $this->requiredString($option, 'pickup_local_date', self::ENDPOINT_OPTIONS);
            $intervals = $this->requiredArray(
                $option,
                'pickup_local_time_intervals',
                self::ENDPOINT_OPTIONS,
            );
            foreach ($intervals as $interval) {
                $interval = $this->requiredObject($interval, self::ENDPOINT_OPTIONS);
                $result[] = new PickupOption(
                    $date,
                    $this->requiredString($interval, 'from', self::ENDPOINT_OPTIONS)
                        . '-'
                        . $this->requiredString($interval, 'to', self::ENDPOINT_OPTIONS),
                );
            }
        }

        return $result;
    }

    public function createPickup(CreatePickupRequest $request): CreatedPickup
    {
        $payload = $this->post(
            self::ENDPOINT_CREATE,
            [
                'station_id'                 => $request->getStationId(),
                'pickup_local_date'          => $request->getPickupLocalDate(),
                'pickup_local_time_interval' => $request->getPickupLocalTimeInterval(),
                'parameters'                 => [
                    'volume_m3'   => $request->getVolumeM3(),
                    'weight_g'    => $request->getWeightGrams(),
                    'requirements' => [
                        'loaders_required' => $request->areLoadersRequired(),
                    ],
                ],
            ],
        );

        return new CreatedPickup($this->requiredString($payload, 'pickup_id', self::ENDPOINT_CREATE));
    }

    public function cancelPickup(string $pickupId): void
    {
        $this->requiredIdentifier($pickupId, 'Pickup ID is required.');
        $response = $this->sendPost(self::ENDPOINT_CANCEL, [ 'pickup_id' => $pickupId ]);
        if (200 !== $response->getStatusCode()) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::http(self::ENDPOINT_CANCEL, $response->getStatusCode());
        }
    }

    /** @return array<string, CourierPickup> keyed by provider pickup ID */
    public function listScheduledPickups(string $stationId): array
    {
        $this->requiredIdentifier($stationId, 'Station ID is required.');
        $payload = $this->post(self::ENDPOINT_SCHEDULED_LIST, [ 'filter' => [ 'station_id' => $stationId ] ]);

        return $this->mapPickups($payload, self::ENDPOINT_SCHEDULED_LIST);
    }

    public function retrievePickup(string $pickupId): CourierPickup
    {
        $this->requiredIdentifier($pickupId, 'Pickup ID is required.');
        $payload = $this->post(self::ENDPOINT_RETRIEVE, [ 'pickup_id' => $pickupId ]);
        $wirePickup = $this->requiredObject(
            $this->requiredProperty($payload, 'pickups', self::ENDPOINT_RETRIEVE),
            self::ENDPOINT_RETRIEVE,
        );
        $pickup = $this->mapPickup($wirePickup, self::ENDPOINT_RETRIEVE);
        if ($pickupId !== $pickup->getPickupId()) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::transport(self::ENDPOINT_RETRIEVE, 'invalid_payload');
        }

        return $pickup;
    }

    /** @param array<string, mixed> $requestPayload */
    private function post(string $endpoint, array $requestPayload): stdClass
    {
        return $this->decodeSuccessPayload($this->sendPost($endpoint, $requestPayload), $endpoint);
    }

    /** @param array<string, mixed> $requestPayload */
    private function sendPost(string $endpoint, array $requestPayload): HttpResponse
    {
        try {
            $body = json_encode($requestPayload, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::transport($endpoint, 'invalid_payload');
        }
        $requestPayload = [];

        $response = $this->transport->request(
            new HttpRequest(
                'POST',
                rtrim($this->configuration->getBaseUrl(), '/') . $endpoint,
                [
                    'Authorization' => 'Bearer ' . $this->configuration->getToken(),
                    'Content-Type'  => 'application/json',
                    'Accept'         => 'application/json',
                ],
                $body,
                $this->configuration->getTimeout(),
                $this->configuration->getConnectTimeout(),
            ),
        );
        $body = '';

        return $response;
    }

    private function decodeSuccessPayload(HttpResponse $response, string $endpoint): stdClass
    {
        if (200 > $response->getStatusCode() || 299 < $response->getStatusCode()) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::http($endpoint, $response->getStatusCode());
        }

        try {
            $payload = json_decode($response->getBody(), false, 512, JSON_BIGINT_AS_STRING | JSON_THROW_ON_ERROR);
        } catch (Throwable $exception) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::transport($endpoint, 'invalid_payload');
        }
        if (! $payload instanceof stdClass) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::transport($endpoint, 'invalid_payload');
        }

        return $payload;
    }

    /** @return array<string, CourierPickup> */
    private function mapPickups(stdClass $payload, string $endpoint): array
    {
        $wirePickups = $this->requiredArray($payload, 'pickups', $endpoint);
        $pickups = [];
        foreach ($wirePickups as $wirePickup) {
            $pickup = $this->mapPickup($this->requiredObject($wirePickup, $endpoint), $endpoint);
            if (array_key_exists($pickup->getPickupId(), $pickups)) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
                throw DeliveryApiErrorMapper::transport($endpoint, 'invalid_payload');
            }
            $pickups[ $pickup->getPickupId() ] = $pickup;
        }

        return $pickups;
    }

    private function mapPickup(stdClass $wirePickup, string $endpoint): CourierPickup
    {
        return new CourierPickup(
            $this->requiredString($wirePickup, 'pickup_id', $endpoint),
            $this->requiredString($wirePickup, 'pickup_status', $endpoint),
        );
    }

    /** @param mixed $value */
    private function requiredObject($value, string $endpoint): stdClass
    {
        if (! $value instanceof stdClass) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::transport($endpoint, 'invalid_payload');
        }

        return $value;
    }

    /** @return array<int, mixed> */
    private function requiredArray(stdClass $payload, string $property, string $endpoint): array
    {
        $value = $this->requiredProperty($payload, $property, $endpoint);
        if (! is_array($value)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::transport($endpoint, 'invalid_payload');
        }

        return $value;
    }

    /** @return mixed */
    private function requiredProperty(stdClass $payload, string $property, string $endpoint)
    {
        if (! property_exists($payload, $property)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::transport($endpoint, 'invalid_payload');
        }

        return $payload->{$property};
    }

    private function requiredString(stdClass $payload, string $property, string $endpoint): string
    {
        $value = $this->requiredProperty($payload, $property, $endpoint);
        if (! is_string($value) || '' === trim($value)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::transport($endpoint, 'invalid_payload');
        }

        return $value;
    }

    private function requiredIdentifier(string $identifier, string $message): void
    {
        if ('' === trim($identifier)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception data is internal; presentation adapters escape output.
            throw new \InvalidArgumentException($message);
        }
    }
}
