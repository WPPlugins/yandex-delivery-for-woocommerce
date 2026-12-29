<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http;

use DateTimeImmutable;
use InvalidArgumentException;
use Throwable;
use Yandex\Delivery\WooCommerce\Domain\Dto\CancellationAccepted;
use Yandex\Delivery\WooCommerce\Application\Quote\Response\QuoteResponseNormalizer;
use Yandex\Delivery\WooCommerce\Application\Shipment\Confirm\ConfirmationRejected;
use Yandex\Delivery\WooCommerce\Domain\Dto\ConfirmedShipment;
use Yandex\Delivery\WooCommerce\Domain\Dto\DeliveryQuote;
use Yandex\Delivery\WooCommerce\Domain\Dto\Offer;
use Yandex\Delivery\WooCommerce\Domain\Dto\ReconciliationResult;
use Yandex\Delivery\WooCommerce\Domain\Dto\ShipmentStatus;
use Yandex\Delivery\WooCommerce\Domain\Dto\ShipmentTrackingInfo;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\Quote\QuoteResponseMapper;
use Yandex\Delivery\WooCommerce\Ports\ErrorLogger;
use Yandex\Delivery\WooCommerce\Security\Input\PlainTextIdentifier;

/** Validates literal API JSON and maps only its documented success fields. */
final class DeliveryApiResponseMapper
{
    private const QUOTE_ENDPOINT = '/pricing-calculator';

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

    /** @return array<string, mixed> */
    public function decode(string $body, string $endpoint): array
    {
        if (self::QUOTE_ENDPOINT === $endpoint) {
            return (new QuoteResponseMapper($this->logger))->decode($body, $endpoint);
        }

        try {
            $decoded = json_decode($body, true, 512, JSON_BIGINT_AS_STRING | JSON_THROW_ON_ERROR);
        } catch (Throwable $exception) {
            $this->report('provider_response.invalid_json', 'decode', $exception);
            $body = '';
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::transport($endpoint, 'invalid_json');
        }

        if (! is_array($decoded) || ! preg_match('/^\s*\{/', $body)) {
            $body    = '';
            $decoded = [];
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::transport($endpoint, 'invalid_payload');
        }

        if (isset($decoded['error'])) {
            $errorCode = self::errorCode($decoded['error']);
            $body      = '';
            $decoded   = [];
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::api($endpoint, $errorCode);
        }

        if (array_key_exists('errors', $decoded)) {
            if (! is_array($decoded['errors'])) {
                $body    = '';
                $decoded = [];
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
                throw DeliveryApiErrorMapper::transport($endpoint, 'invalid_payload');
            }
            if ([] !== $decoded['errors']) {
                $errorCode = self::errorCode(reset($decoded['errors']));
                $body      = '';
                $decoded   = [];
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
                throw DeliveryApiErrorMapper::api($endpoint, $errorCode);
            }
        }

        if (array_key_exists('success', $decoded)) {
            if (! is_bool($decoded['success'])) {
                $body    = '';
                $decoded = [];
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
                throw DeliveryApiErrorMapper::transport($endpoint, 'invalid_payload');
            }
            if (false === $decoded['success']) {
                $errorCode = self::errorCode($decoded['code'] ?? 'api_error');
                $body      = '';
                $decoded   = [];
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
                throw DeliveryApiErrorMapper::api($endpoint, $errorCode);
            }
        }

        if (isset($decoded['data']) && is_array($decoded['data'])) {
            return $decoded['data'];
        }

        return $decoded;
    }

    /** Quote success requires pricing_total only; identity is internal. */
    /** @param array<string, mixed> $payload */
    public function quote(
        array $payload,
        string $endpoint,
        string $identitySeed,
        DateTimeImmutable $expiresAt
    ): DeliveryQuote {
        return (new QuoteResponseMapper($this->logger))
            ->normalize($payload, $endpoint, $identitySeed, $expiresAt)
            ->getQuote();
    }

    /**
     * Convert a quote without letting an exception retain the raw provider
     * payload in a caller-visible trace.
     *
     * @param array<string, mixed> $payload
     * @return array{quote: DeliveryQuote|null, error_code: string|null}
     */
    public function quoteOutcome(
        array $payload,
        string $endpoint,
        string $identitySeed,
        DateTimeImmutable $expiresAt
    ): array {
        try {
            return [
                'quote'      => $this->quote($payload, $endpoint, $identitySeed, $expiresAt),
                'error_code' => null,
            ];
        } catch (DeliveryApiTransportException $exception) {
            $payload = [];

            return [
                'quote'      => null,
                'error_code' => $exception->getErrorCode(),
            ];
        }
    }

    /** @param array<string, mixed> $payload */
    public function offer(array $payload, string $endpoint): Offer
    {
        try {
            if (! array_key_exists('offers', $payload) || ! is_array($payload['offers'])) {
                throw new InvalidArgumentException('Offers array is missing.');
            }

            $offers = array_values($payload['offers']);
            if ([] === $offers || ! is_array($offers[0])) {
                throw new InvalidArgumentException('Offers are missing.');
            }

            $offer = $offers[0];
            $details = $offer['offer_details'] ?? [];
            $price = $details['pricing_total'] ?? $details['pricing'] ?? null;
            try {
                $money = QuoteResponseNormalizer::pricingTotal($price);
            } catch (InvalidArgumentException $exception) {
                $money = null;
            }
            $intervals = [];
            foreach (['delivery_interval', 'pickup_interval'] as $key) {
                $min = self::offerTimestamp($details[$key]['min'] ?? null);
                $max = self::offerTimestamp($details[$key]['max'] ?? null);
                if (null !== $min && null !== $max && $max >= $min) {
                    $intervals[$key] = [$min, $max];
                }
            }

            return new Offer(
                self::providerIdentifier($offer, 'offer_id'),
                $money,
                self::offerTimestamp($offer['expires_at'] ?? null),
                $intervals,
            );
        } catch (Throwable $exception) {
            $this->report('provider_response.invalid_offer', 'offer', $exception);
            $payload = [];
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::transport($endpoint, 'invalid_offer');
        }
    }

    /** @param mixed $value */
    private static function offerTimestamp($value): ?int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }
        if (is_string($value) && 1 === preg_match('/^\d{4}-\d{2}-\d{2}T[0-9:.]+Z$/D', $value)) {
            $timestamp = strtotime($value);
            return false === $timestamp ? null : $timestamp;
        }
        return null;
    }

    public function confirmationRejection(string $body, int $status): ?string
    {
        // Cargo API proxies these two definitive pre-creation responses from the offers service.
        if (404 !== $status) {
            return null;
        }
        $payload = json_decode($body, true);
        $code = $payload['code'] ?? null;
        if (ConfirmationRejected::EXPIRED === $code) {
            return ConfirmationRejected::EXPIRED;
        }
        if (ConfirmationRejected::PAYMENT !== $code) {
            return null;
        }
        if ('Оферта не акцептована' === ($payload['message'] ?? null)) {
            return ConfirmationRejected::CONTRACT;
        }
        return in_array(
            $payload['message'] ?? null,
            ['На корпоративном счёте недостаточно денег', 'Недостаточно средств на балансе', 'insufficient_balance'],
            true,
        ) ? ConfirmationRejected::BALANCE : ConfirmationRejected::PAYMENT;
    }

    /** Confirm success requires request_id only. */
    /** @param array<string, mixed> $payload */
    public function confirmedShipment(array $payload, string $endpoint): ConfirmedShipment
    {
        try {
            return new ConfirmedShipment(self::providerIdentifier($payload, 'request_id'));
        } catch (Throwable $exception) {
            $this->report('provider_response.invalid_confirmation', 'confirmation', $exception);
            $payload = [];
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::transport($endpoint, 'invalid_confirmation');
        }
    }

    /** @param array<string, mixed> $payload */
    public function history(array $payload, string $endpoint): ShipmentStatus
    {
        try {
            $history = $payload['state_history'] ?? null;
            if (! is_array($history)) {
                throw new InvalidArgumentException('State history is missing.');
            }
            if ([] === $history) {
                return ShipmentStatus::awaitingFirstStatus();
            }

            $statuses = [];
            foreach ($history as $entry) {
                if (! is_array($entry)) {
                    throw new InvalidArgumentException('State history item is invalid.');
                }
                $statuses[] = strtolower(self::stringValue($entry, [ 'status' ]));
            }

            $payload = [];
            $latest = $statuses[count($statuses) - 1];
            // RETURN_RETURNED and SORTING_CENTER_RETURN_RETURNED mean the
            // goods reached the sender; the preceding RETURN_* states are
            // still part of the return journey. A cancellation starts that
            // journey after the parcel has entered logistics, so only a
            // cancellation history with no documented logistics state is
            // terminal here.
            $terminal = in_array(
                $latest,
                [
                    'delivery_delivered',
                    'particularly_delivered',
                    'return_returned',
                    'sorting_center_return_returned',
                ],
                true,
            ) || ('cancelled' === $latest && $this->isPreShipmentCancellation($statuses));

            return new ShipmentStatus($latest, $terminal, $statuses);
        } catch (Throwable $exception) {
            $this->report('provider_response.invalid_history', 'history', $exception);
            $payload = [];
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::transport($endpoint, 'invalid_history');
        }
    }

    /** @param array<string, mixed> $payload */
    public function requestInfo(array $payload, string $endpoint): ShipmentTrackingInfo
    {
        $nested = isset($payload['request']) && is_array($payload['request']) ? $payload['request'] : [];
        $number = $payload['courier_order_id'] ?? $nested['courier_order_id'] ?? null;
        $url = $payload['sharing_url'] ?? $nested['sharing_url'] ?? null;
        foreach ([$number, $url] as $value) {
            if (null !== $value && (! is_string($value) || '' === trim($value))) {
                $payload = [];
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
                throw DeliveryApiErrorMapper::transport($endpoint, 'invalid_request_info');
            }
        }

        return new ShipmentTrackingInfo(
            null === $number ? null : trim($number),
            null === $url ? null : trim($url),
        );
    }

    /** @param array<string, mixed> $payload */
    public function cancellation(array $payload, string $requestId, string $endpoint): CancellationAccepted
    {
        try {
            $status = self::stringValue($payload, [ 'status' ]);
            foreach ([ 'reason', 'description' ] as $field) {
                if (! array_key_exists($field, $payload) || ! is_string($payload[ $field ])) {
                    throw new InvalidArgumentException('Cancellation response is incomplete.');
                }
            }
            if ('ERROR' === $status) {
                $payload = [];
                throw DeliveryApiErrorMapper::api($endpoint, 'cancellation_rejected');
            }
            if (! in_array($status, [ 'CREATED', 'SUCCESS' ], true)) {
                throw new InvalidArgumentException('Cancellation response status is invalid.');
            }

            $payload = [];
            return new CancellationAccepted($requestId);
        } catch (DeliveryApiErrorException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            $this->report('provider_response.invalid_cancellation', 'cancellation', $exception);
            $payload = [];
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::api($endpoint, 'invalid_cancellation');
        }
    }

    /** @param array<string, mixed> $payload */
    public function reconciliation(
        array $payload,
        string $operatorRequestId
    ): ReconciliationResult {
        $matchedCode = $payload['request']['info']['operator_request_id'] ?? null;
        $matchedStation = $payload['request']['source']['platform_station']['platform_id'] ?? null;
        $requestId = $payload['request_id'] ?? null;
        if (
            ! is_string($matchedCode) || $matchedCode !== $operatorRequestId
            || ! is_string($requestId)
            || trim($requestId) !== $requestId
            || ! PlainTextIdentifier::isValid($requestId, 128)
        ) {
            return ReconciliationResult::manualActionRequired();
        }

        return ReconciliationResult::confirmed(
            new ConfirmedShipment($requestId),
            is_string($matchedStation) ? $matchedStation : null,
        );
    }

    /**
     * A cancellation is terminal only when the provider has not reported a
     * logistics state from which a physical return can follow.
     *
     * @param string[] $statuses
     */
    private function isPreShipmentCancellation(array $statuses): bool
    {
        $beforeCancellation = array_slice($statuses, 0, -1);
        if ([] === $beforeCancellation) {
            return false;
        }

        foreach ($beforeCancellation as $status) {
            if (! in_array($status, [ 'created', 'validating_error' ], true)) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, mixed> $payload */
    public function status(array $payload, string $endpoint): ShipmentStatus
    {
        try {
            $value = strtolower(self::stringValue($payload, [ 'status' ]));

            // Terminal evidence must be introduced explicitly at a typed DTO
            // boundary, never inferred from an undocumented wire status list.
            return new ShipmentStatus($value, false, [ $value ]);
        } catch (Throwable $exception) {
            $this->report('provider_response.invalid_status', 'status', $exception);
            $payload = [];
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::transport($endpoint, 'invalid_status');
        }
    }

    /** @param array<string, mixed> $payload
     * @param string[]             $keys
     * @return mixed
     */
    private static function value(array $payload, array $keys)
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $payload)) {
                return $payload[ $key ];
            }
        }

        throw new InvalidArgumentException('Required response field is missing.');
    }

    /** @param array<string, mixed> $payload
     * @param string[]             $keys
     */
    private static function stringValue(array $payload, array $keys): string
    {
        $value = self::value($payload, $keys);
        if (! is_string($value) && ! is_int($value)) {
            throw new InvalidArgumentException('Response field is not scalar.');
        }

        $value = trim((string) $value);
        if ('' === $value) {
            throw new InvalidArgumentException('Response field is empty.');
        }

        return $value;
    }

    /** @param array<string,mixed> $payload */
    private static function providerIdentifier(array $payload, string $field): string
    {
        $id = self::stringValue($payload, [$field]);
        if (! PlainTextIdentifier::isValid($id, 128)) {
            throw new InvalidArgumentException('Provider identifier is invalid.');
        }

        return $id;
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

    /** @param mixed $error */
    private static function errorCode($error): string
    {
        if (is_array($error)) {
            $error = $error['code'] ?? ($error['error_code'] ?? 'api_error');
        }

        if (! is_string($error) || ! in_array($error, self::API_ERROR_CODES, true)) {
            return 'api_error';
        }

        return $error;
    }
}
