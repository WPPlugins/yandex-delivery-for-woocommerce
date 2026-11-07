<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\Quote;

use DateTimeImmutable;
use Throwable;
use Yandex\Delivery\WooCommerce\Application\Quote\Response\QuoteResponse;
use Yandex\Delivery\WooCommerce\Application\Quote\Response\QuoteResponseNormalizer;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\DeliveryApiErrorMapper;
use Yandex\Delivery\WooCommerce\Ports\ErrorLogger;

/**
 * Converts a literal pricing-calculator HTTP response into a successful quote.
 *
 * The API body is deliberately not exposed by failures. It can contain a
 * customer address, token-adjacent diagnostics, or API details unsuitable for
 * callers. Unknown response fields are ignored rather than interpreted.
 */
final class QuoteResponseMapper
{
    /** @var string[] */
    private const API_ERROR_CODES = [
        'api_error',
        'bad_request',
        'forbidden',
        'internal_error',
        'invalid_token',
        'not_found',
        'rate_limited',
        'timeout',
        'unauthorized',
        'unavailable',
    ];

    /** @var ErrorLogger|null */
    private $logger;

    public function __construct(?ErrorLogger $logger = null)
    {
        $this->logger = $logger;
    }

    /**
     * @throws \Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\DeliveryApiHttpException
     * @throws \Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\DeliveryApiErrorException
     * @throws \Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\DeliveryApiTransportException
     */
    public function map(
        int $statusCode,
        string $body,
        string $endpoint,
        string $identitySeed,
        DateTimeImmutable $expiresAt
    ): QuoteResponse {
        if (200 > $statusCode || 299 < $statusCode) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::http($endpoint, $statusCode);
        }

        return $this->normalize($this->decode($body, $endpoint), $endpoint, $identitySeed, $expiresAt);
    }

    /** @return array<string, mixed> */
    public function decode(string $body, string $endpoint): array
    {
        try {
            $wirePayload = json_decode($body, false, 512, JSON_BIGINT_AS_STRING | JSON_THROW_ON_ERROR);
        } catch (Throwable $exception) {
            $this->report('provider_response.invalid_quote_json', 'quote_decode', $exception);
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::transport($endpoint, 'invalid_json');
        }

        if (! $wirePayload instanceof \stdClass) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::transport($endpoint, 'invalid_payload');
        }

        self::assertErrorsList($wirePayload, $endpoint);
        $payload = self::objectToArray($wirePayload);
        $this->throwForApiError($payload, $endpoint);
        if (array_key_exists('data', $payload)) {
            if (! ($wirePayload->data instanceof \stdClass)) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
                throw DeliveryApiErrorMapper::transport($endpoint, 'invalid_payload');
            }

            self::assertErrorsList($wirePayload->data, $endpoint);
            $payload = $payload['data'];
            $this->throwForApiError($payload, $endpoint);
        }

        return $payload;
    }

    /** @param array<string, mixed> $payload */
    public function normalize(
        array $payload,
        string $endpoint,
        string $identitySeed,
        DateTimeImmutable $expiresAt
    ): QuoteResponse {
        try {
            return (new QuoteResponseNormalizer())->normalize($payload, $identitySeed, $expiresAt);
        } catch (Throwable $exception) {
            $this->report('provider_response.invalid_quote', 'quote_normalize', $exception);
            $payload = [];
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::transport($endpoint, 'invalid_quote');
        }
    }

    /** @return never */
    public function timeout(string $endpoint): void
    {
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
        throw DeliveryApiErrorMapper::transport($endpoint, 'timeout');
    }

    /** @param array<string, mixed> $payload */
    private function throwForApiError(array $payload, string $endpoint): void
    {
        if (array_key_exists('success', $payload) && ! is_bool($payload['success'])) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::transport($endpoint, 'invalid_payload');
        }

        if (array_key_exists('error', $payload)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::api($endpoint, self::apiCode($payload['error']));
        }

        if (array_key_exists('errors', $payload)) {
            if (! is_array($payload['errors'])) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
                throw DeliveryApiErrorMapper::transport($endpoint, 'invalid_payload');
            }
            if ([] !== $payload['errors']) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
                throw DeliveryApiErrorMapper::api($endpoint, self::apiCode(reset($payload['errors'])));
            }
        }

        if (false === ($payload['success'] ?? true)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::api($endpoint, self::apiCode($payload['code'] ?? 'api_error'));
        }
    }

    private static function assertErrorsList(\stdClass $payload, string $endpoint): void
    {
        if (property_exists($payload, 'errors') && ! is_array($payload->errors)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::transport($endpoint, 'invalid_payload');
        }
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

    /** @return array<string, mixed> */
    private static function objectToArray(\stdClass $value): array
    {
        $result = [];
        foreach (get_object_vars($value) as $key => $item) {
            $result[ $key ] = self::arrayValue($item);
        }

        return $result;
    }

    /** @param mixed $value
     * @return mixed
     */
    private static function arrayValue($value)
    {
        if ($value instanceof \stdClass) {
            return self::objectToArray($value);
        }
        if (! is_array($value)) {
            return $value;
        }

        return array_map([ self::class, 'arrayValue' ], $value);
    }

    /** @param mixed $error */
    private static function apiCode($error): string
    {
        if (is_array($error)) {
            $error = $error['code'] ?? ($error['error_code'] ?? 'api_error');
        }

        return is_string($error) && in_array($error, self::API_ERROR_CODES, true) ? $error : 'api_error';
    }
}
