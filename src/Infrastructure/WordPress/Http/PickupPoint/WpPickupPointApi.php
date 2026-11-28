<?php

declare(strict_types=1);

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Typed provider errors are never rendered here.

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\PickupPoint;

use InvalidArgumentException;
use JsonException;
use stdClass;
use Throwable;
use Yandex\Delivery\WooCommerce\Domain\Dto\PickupPoint\PickupPointPage;
use Yandex\Delivery\WooCommerce\Domain\Dto\PickupPoint\PickupPointSearchQuery;
use Yandex\Delivery\WooCommerce\Domain\Model\PickupPoint;
use Yandex\Delivery\WooCommerce\Domain\Model\PickupPoint\PickupPointDayOff;
use Yandex\Delivery\WooCommerce\Domain\Model\PickupPoint\PickupPointSchedule;
use Yandex\Delivery\WooCommerce\Domain\Model\PickupPoint\PickupPointScheduleRestriction;
use Yandex\Delivery\WooCommerce\Domain\Model\PickupPoint\PickupPointServices;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\DeliveryApiErrorMapper;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\HttpRequest;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\HttpTransport;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\WpHttpTransport;
use Yandex\Delivery\WooCommerce\Ports\PickupPointApi;
use Yandex\Delivery\WooCommerce\Security\Contour\ContourRegistry;
use Yandex\Delivery\WooCommerce\Security\Input\DeliveryToken;
use Yandex\Delivery\WooCommerce\Security\Input\PlainTextIdentifier;

/** Provider adapter for pickup-point list operations and the merchant catalog cache. */
final class WpPickupPointApi implements PickupPointApi
{
    private const ENDPOINT = '/pickup-points/list';
    private const MAX_RESPONSE_BYTES = 16777216;
    private const MAX_CATALOG_RESPONSE_BYTES = 8388608;
    private const MAX_CATALOG_POINTS = 10000;
    private const MAX_CITY_CANDIDATES_PER_GROUP = 3;
    private const DROPOFF_CACHE_TTL = 300;

    /** @var ContourRegistry */ private $contours;
    /** @var string */ private $contour;
    /** @var string */ private $token;
    /** @var HttpTransport */ private $transport;
    /** @var int */ private $timeout;

    public function __construct(
        ContourRegistry $contours,
        string $contour,
        string $token,
        ?HttpTransport $transport = null,
        int $timeout = 20
    ) {
        $rawToken = $token;
        $token = '';
        if (! DeliveryToken::isValid($rawToken) || 0 >= $timeout) {
            throw new InvalidArgumentException('Pickup point API token and timeout are required.');
        }

        $this->contours  = $contours;
        $this->contour   = $contour;
        $this->token     = $rawToken;
        $this->transport = $transport ?? new WpHttpTransport();
        $this->timeout   = $timeout;
    }

    public function search(PickupPointSearchQuery $query): PickupPointPage
    {
        $payload = $query->toPayload();
        // City catalogs only; assignment lookups must stay fresh.
        $cacheKey = $this->isCityCatalog($payload)
            ? 'ydwc_dropoff_city_v1_' . hash(
                'sha256',
                $this->contours->get($this->contour)->getBaseUrl() . "\0" . $this->token
                    . "\0" . $payload['geo_id'],
            )
            : null;
        if (null !== $cacheKey) {
            $cached = $this->cachedCatalog(get_transient($cacheKey));
            if (null !== $cached) {
                return $cached;
            }
        }

        $page = $this->requestPage($payload);
        if (null !== $cacheKey) {
            // Keep only the merchant projection, not thousands of serialized schedule/service objects.
            $rows = array_map(static function (PickupPoint $point): array {
                return [
                    $point->getId(), $point->getName(), $point->getFullAddress(),
                    $point->getLat(), $point->getLong(), $point->getType(),
                    $point->getPaymentMethods(), $point->isAvailableForDropoff(),
                ];
            }, $page->getPoints());
            set_transient(
                $cacheKey,
                json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                self::DROPOFF_CACHE_TTL,
            );
        }

        return $page;
    }

    /** @param mixed $cached */
    private function cachedCatalog($cached): ?PickupPointPage
    {
        if (! is_string($cached) || strlen($cached) > self::MAX_CATALOG_RESPONSE_BYTES) {
            return null;
        }
        try {
            $rows = json_decode($cached, false, 512, JSON_THROW_ON_ERROR);
            if (! is_array($rows) || count($rows) > self::MAX_CATALOG_POINTS || array_values($rows) !== $rows) {
                return null;
            }
            $points = [];
            foreach ($rows as $row) {
                if (! is_array($row) || count($row) !== 8 || array_values($row) !== $row) {
                    return null;
                }
                $points[] = new PickupPoint(...$row);
            }
            return new PickupPointPage($points);
        } catch (Throwable $exception) {
            return null;
        }
    }

    /** @param callable(PickupPoint): ?int $priorityForPoint Null excludes a point. */
    public function cityCandidates(PickupPointSearchQuery $query, callable $priorityForPoint): PickupPointPage
    {
        return $this->requestPage($query->toPayload(), $priorityForPoint);
    }

    public function findById(string $pickupPointId): PickupPoint
    {
        if (! PlainTextIdentifier::isValid($pickupPointId)) {
            throw new InvalidArgumentException('Pickup point ID is invalid.');
        }
        $pickupPointId = trim($pickupPointId);
        if ('' === $pickupPointId) {
            throw DeliveryApiErrorMapper::api(self::ENDPOINT, 'missing_pickup_point_id');
        }

        $page = $this->requestPage([ 'pickup_point_ids' => [ $pickupPointId ] ]);
        $points = $page->getPoints();
        if (1 !== count($points) || $pickupPointId !== $points[0]->getId()) {
            throw DeliveryApiErrorMapper::api(self::ENDPOINT, 'pickup_point_id_mismatch');
        }

        return $points[0];
    }

    /** @param array<string, mixed> $payload */
    private function requestPage(array $payload, ?callable $priorityForPoint = null): PickupPointPage
    {
        // Bound the body before WordPress buffers it; never retry without the city.
        $maxResponseBytes = $this->isCityCatalog($payload)
            ? self::MAX_CATALOG_RESPONSE_BYTES
            : self::MAX_RESPONSE_BYTES;
        try {
            $body = json_encode($payload, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw DeliveryApiErrorMapper::transport(self::ENDPOINT, 'invalid_payload');
        }

        $request = new HttpRequest(
            'POST',
            rtrim($this->contours->get($this->contour)->getBaseUrl(), '/') . self::ENDPOINT,
            [
                'Authorization' => 'Bearer ' . $this->token,
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ],
            $body,
            $this->timeout,
            null,
            $maxResponseBytes,
        );
        $body = '';

        $response = $this->transport->request($request);
        if (200 > $response->getStatusCode() || 299 < $response->getStatusCode()) {
            throw DeliveryApiErrorMapper::http(self::ENDPOINT, $response->getStatusCode());
        }

        $responseBody = $response->getBody();
        if ($maxResponseBytes < strlen($responseBody)) {
            throw DeliveryApiErrorMapper::transport(self::ENDPOINT, 'response_too_large');
        }

        return $this->mapPage($responseBody, $this->isCityCatalog($payload), $priorityForPoint);
    }

    /** @param array<string, mixed> $payload */
    private function isCityCatalog(array $payload): bool
    {
        return isset($payload['geo_id']) && is_int($payload['geo_id']) && 0 < $payload['geo_id']
            && ['available_for_dropoff' => true, 'geo_id' => $payload['geo_id']] === $payload;
    }

    private function mapPage(string $body, bool $catalog, ?callable $priorityForPoint): PickupPointPage
    {
        try {
            if ($catalog || null !== $priorityForPoint) {
                [$payload, $wirePoints] = (new PickupPointCatalogDecoder())->decode($body);
            } else {
                $payload = json_decode($body, false, 512, JSON_BIGINT_AS_STRING | JSON_THROW_ON_ERROR);
                $wirePoints = null;
            }
        } catch (Throwable $exception) {
            throw DeliveryApiErrorMapper::transport(self::ENDPOINT, 'invalid_payload');
        }

        if (! $payload instanceof stdClass) {
            throw DeliveryApiErrorMapper::transport(self::ENDPOINT, 'invalid_payload');
        }
        if (property_exists($payload, 'error')) {
            throw DeliveryApiErrorMapper::api(self::ENDPOINT, $this->errorCode($payload->error));
        }
        if (! property_exists($payload, 'points') || ! is_array($payload->points)) {
            throw DeliveryApiErrorMapper::transport(self::ENDPOINT, 'invalid_payload');
        }
        $points = [];
        $candidatesByPriority = [];
        try {
            foreach ($wirePoints ?? $payload->points as $wirePoint) {
                if ($catalog && count($points) >= self::MAX_CATALOG_POINTS) {
                    throw DeliveryApiErrorMapper::transport(self::ENDPOINT, 'response_too_large');
                }
                $point = $this->mapPoint($wirePoint, $catalog);
                if (null === $priorityForPoint) {
                    $points[] = $point;
                    continue;
                }
                $priority = $priorityForPoint($point);
                if (
                    null !== $priority
                    && count($candidatesByPriority[$priority] ?? []) < self::MAX_CITY_CANDIDATES_PER_GROUP
                ) {
                    $candidatesByPriority[$priority][$point->getId()] = $point;
                }
            }
        } catch (JsonException | InvalidArgumentException $exception) {
            throw DeliveryApiErrorMapper::transport(self::ENDPOINT, 'invalid_payload');
        }

        ksort($candidatesByPriority, SORT_NUMERIC);
        foreach ($candidatesByPriority as $candidates) {
            $points = array_merge($points, array_values($candidates));
        }

        return new PickupPointPage($points);
    }

    /** @param mixed $wirePoint */
    private function mapPoint($wirePoint, bool $catalog = false): PickupPoint
    {
        if (! $wirePoint instanceof stdClass) {
            throw DeliveryApiErrorMapper::transport(self::ENDPOINT, 'invalid_payload');
        }

        $id = $this->requiredString($wirePoint, 'id');
        $position = $this->requiredObject($wirePoint, 'position');
        $address = $this->requiredObject($wirePoint, 'address');
        $fullAddress = $this->requiredString($address, 'full_address');
        $name = $this->requiredStringOrFallback($wirePoint, 'name', $fullAddress);
        $latitude = $this->requiredCoordinate($position, 'latitude', -90.0, 90.0);
        $longitude = $this->requiredCoordinate($position, 'longitude', -180.0, 180.0);
        $type = $this->requiredString($wirePoint, 'type');
        $paymentMethods = $this->paymentMethods($wirePoint);
        $availableForDropoff = $this->requiredBoolean($wirePoint, 'available_for_dropoff');

        try {
            return new PickupPoint(
                $id,
                $name,
                $fullAddress,
                $latitude,
                $longitude,
                $type,
                $paymentMethods,
                $availableForDropoff,
                $catalog ? null : $this->optionalString($wirePoint, 'operator_id'),
                $catalog ? null : $this->schedule($wirePoint),
                $catalog ? [] : $this->dayOffs($wirePoint),
                $catalog ? null : $this->services($wirePoint),
                $catalog ? false : ($this->optionalBoolean($wirePoint, 'is_market_partner') ?? false),
            );
        } catch (InvalidArgumentException $exception) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain error mapping is not output.
            throw DeliveryApiErrorMapper::transport(self::ENDPOINT, 'invalid_payload');
        }
    }

    private function requiredString(stdClass $payload, string $key): string
    {
        if (! property_exists($payload, $key) || ! is_string($payload->{$key}) || '' === trim($payload->{$key})) {
            throw DeliveryApiErrorMapper::transport(self::ENDPOINT, 'invalid_payload');
        }

        return $payload->{$key};
    }

    private function requiredStringOrFallback(stdClass $payload, string $key, string $fallback): string
    {
        if (! property_exists($payload, $key) || ! is_string($payload->{$key})) {
            throw DeliveryApiErrorMapper::transport(self::ENDPOINT, 'invalid_payload');
        }

        return '' === trim($payload->{$key}) ? $fallback : $payload->{$key};
    }

    private function requiredObject(stdClass $payload, string $key): stdClass
    {
        if (! property_exists($payload, $key) || ! $payload->{$key} instanceof stdClass) {
            throw DeliveryApiErrorMapper::transport(self::ENDPOINT, 'invalid_payload');
        }

        return $payload->{$key};
    }

    private function requiredCoordinate(stdClass $payload, string $key, float $minimum, float $maximum): float
    {
        if (! property_exists($payload, $key) || ! is_numeric($payload->{$key})) {
            throw DeliveryApiErrorMapper::transport(self::ENDPOINT, 'invalid_payload');
        }
        $value = (float) $payload->{$key};
        if (is_infinite($value) || is_nan($value) || $minimum > $value || $maximum < $value) {
            throw DeliveryApiErrorMapper::transport(self::ENDPOINT, 'invalid_payload');
        }

        return $value;
    }

    /** @return string[] */
    private function paymentMethods(stdClass $payload): array
    {
        if (! property_exists($payload, 'payment_methods') || ! is_array($payload->payment_methods)) {
            throw DeliveryApiErrorMapper::transport(self::ENDPOINT, 'invalid_payload');
        }
        $methods = [];
        foreach ($payload->payment_methods as $method) {
            if (! is_string($method) || '' === trim($method)) {
                throw DeliveryApiErrorMapper::transport(self::ENDPOINT, 'invalid_payload');
            }
            $methods[] = $method;
        }

        return $methods;
    }

    private function requiredBoolean(stdClass $payload, string $key): bool
    {
        if (! property_exists($payload, $key) || ! is_bool($payload->{$key})) {
            throw DeliveryApiErrorMapper::transport(self::ENDPOINT, 'invalid_payload');
        }

        return $payload->{$key};
    }

    private function optionalString(stdClass $payload, string $key): ?string
    {
        if (! property_exists($payload, $key) || null === $payload->{$key}) {
            return null;
        }
        if (! is_string($payload->{$key}) || '' === trim($payload->{$key})) {
            throw DeliveryApiErrorMapper::transport(self::ENDPOINT, 'invalid_payload');
        }

        return $payload->{$key};
    }

    private function schedule(stdClass $point): ?PickupPointSchedule
    {
        if (! property_exists($point, 'schedule') || null === $point->schedule) {
            return null;
        }
        if (! $point->schedule instanceof stdClass) {
            throw DeliveryApiErrorMapper::transport(self::ENDPOINT, 'invalid_payload');
        }

        $wire = $point->schedule;
        $timeZone = $this->optionalInteger($wire, 'time_zone');
        $restrictions = [];
        if (property_exists($wire, 'restrictions') && null !== $wire->restrictions) {
            if (! is_array($wire->restrictions)) {
                throw DeliveryApiErrorMapper::transport(self::ENDPOINT, 'invalid_payload');
            }
            foreach ($wire->restrictions as $restriction) {
                $restrictions[] = $this->scheduleRestriction($restriction);
            }
        }

        return new PickupPointSchedule($timeZone, $restrictions);
    }

    /** @param mixed $wire */
    private function scheduleRestriction($wire): PickupPointScheduleRestriction
    {
        if (! $wire instanceof stdClass) {
            throw DeliveryApiErrorMapper::transport(self::ENDPOINT, 'invalid_payload');
        }

        $days = [];
        if (property_exists($wire, 'days') && null !== $wire->days) {
            if (! is_array($wire->days)) {
                throw DeliveryApiErrorMapper::transport(self::ENDPOINT, 'invalid_payload');
            }
            foreach ($wire->days as $day) {
                if (! is_int($day)) {
                    throw DeliveryApiErrorMapper::transport(self::ENDPOINT, 'invalid_payload');
                }
                $days[] = $day;
            }
        }

        return new PickupPointScheduleRestriction(
            $days,
            $this->timeOfDay($wire, 'time_from'),
            $this->timeOfDay($wire, 'time_to'),
        );
    }

    private function timeOfDay(stdClass $restriction, string $key): ?int
    {
        if (! property_exists($restriction, $key) || null === $restriction->{$key}) {
            return null;
        }
        if (! $restriction->{$key} instanceof stdClass) {
            throw DeliveryApiErrorMapper::transport(self::ENDPOINT, 'invalid_payload');
        }

        $hours = $this->requiredInteger($restriction->{$key}, 'hours');
        $minutes = $this->requiredInteger($restriction->{$key}, 'minutes');
        if (0 > $hours || 23 < $hours || 0 > $minutes || 59 < $minutes) {
            throw DeliveryApiErrorMapper::transport(self::ENDPOINT, 'invalid_payload');
        }

        return $hours * 60 + $minutes;
    }

    /** @return PickupPointDayOff[] */
    private function dayOffs(stdClass $point): array
    {
        if (! property_exists($point, 'dayoffs') || null === $point->dayoffs) {
            return [];
        }
        if (! is_array($point->dayoffs)) {
            throw DeliveryApiErrorMapper::transport(self::ENDPOINT, 'invalid_payload');
        }

        $dayOffs = [];
        foreach ($point->dayoffs as $wire) {
            if (! $wire instanceof stdClass) {
                throw DeliveryApiErrorMapper::transport(self::ENDPOINT, 'invalid_payload');
            }
            $dayOffs[] = new PickupPointDayOff(
                $this->requiredInteger($wire, 'date'),
                $this->requiredString($wire, 'date_utc'),
            );
        }

        return $dayOffs;
    }

    private function services(stdClass $point): ?PickupPointServices
    {
        if (! property_exists($point, 'pickup_services') || null === $point->pickup_services) {
            return null;
        }
        if (! $point->pickup_services instanceof stdClass) {
            throw DeliveryApiErrorMapper::transport(self::ENDPOINT, 'invalid_payload');
        }

        return new PickupPointServices(
            $this->optionalBoolean($point->pickup_services, 'is_fitting_allowed'),
            $this->optionalBoolean($point->pickup_services, 'is_partial_refuse_allowed'),
            $this->optionalBoolean($point->pickup_services, 'is_unboxing_allowed'),
        );
    }

    private function optionalBoolean(stdClass $payload, string $key): ?bool
    {
        if (! property_exists($payload, $key) || null === $payload->{$key}) {
            return null;
        }
        if (! is_bool($payload->{$key})) {
            throw DeliveryApiErrorMapper::transport(self::ENDPOINT, 'invalid_payload');
        }

        return $payload->{$key};
    }

    private function optionalInteger(stdClass $payload, string $key): ?int
    {
        if (! property_exists($payload, $key) || null === $payload->{$key}) {
            return null;
        }

        return $this->requiredInteger($payload, $key);
    }

    private function requiredInteger(stdClass $payload, string $key): int
    {
        if (! property_exists($payload, $key) || ! is_int($payload->{$key})) {
            throw DeliveryApiErrorMapper::transport(self::ENDPOINT, 'invalid_payload');
        }

        return $payload->{$key};
    }

    /** @param mixed $error */
    private function errorCode($error): string
    {
        if (is_string($error) && '' !== trim($error)) {
            return $error;
        }
        if (
            $error instanceof stdClass
            && property_exists($error, 'code')
            && is_string($error->code)
            && '' !== trim($error->code)
        ) {
            return $error->code;
        }

        return 'api_error';
    }
}
