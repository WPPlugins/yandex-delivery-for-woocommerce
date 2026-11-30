<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http;

use JsonException;
use Yandex\Delivery\WooCommerce\Application\Shipment\Confirm\ConfirmationRejected;
use Yandex\Delivery\WooCommerce\Domain\Dto\CancellationAccepted;
use Yandex\Delivery\WooCommerce\Domain\Dto\ConfirmedShipment;
use Yandex\Delivery\WooCommerce\Domain\Dto\ConfirmShipmentRequest;
use Yandex\Delivery\WooCommerce\Domain\Dto\CreateShipmentRequest;
use Yandex\Delivery\WooCommerce\Domain\Dto\DeliveryQuote;
use Yandex\Delivery\WooCommerce\Domain\Dto\Offer;
use Yandex\Delivery\WooCommerce\Domain\Dto\QuoteRequest;
use Yandex\Delivery\WooCommerce\Domain\Dto\ReconciliationResult;
use Yandex\Delivery\WooCommerce\Domain\Dto\ShipmentStatus;
use Yandex\Delivery\WooCommerce\Domain\Dto\ShipmentTrackingInfo;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Logging\WooCommerceErrorLogger;
use Yandex\Delivery\WooCommerce\Ports\Clock;
use Yandex\Delivery\WooCommerce\Ports\DeliveryApi;
use Yandex\Delivery\WooCommerce\Ports\ErrorLogger;

/** DeliveryApi adapter using WordPress HTTP through an injectable transport. */
final class WpHttpYandexClient implements DeliveryApi
{
    public const ENDPOINT_QUOTE   = '/pricing-calculator';
    public const ENDPOINT_CREATE  = '/offers/create';
    public const ENDPOINT_CONFIRM = '/offers/confirm';
    public const ENDPOINT_HISTORY = '/request/history';
    public const ENDPOINT_INFO    = '/request/info';
    public const ENDPOINT_CANCEL  = '/request/cancel';

    /** @var DeliveryApiConfiguration */
    private $configuration;

    /** @var HttpTransport */
    private $transport;

    /** @var DeliveryApiResponseMapper */
    private $mapper;

    /** @var Clock */
    private $clock;

    public function __construct(
        DeliveryApiConfiguration $configuration,
        ?HttpTransport $transport = null,
        ?DeliveryApiResponseMapper $mapper = null,
        ?Clock $clock = null,
        ?ErrorLogger $logger = null
    ) {
        $logger = $logger ?? new WooCommerceErrorLogger();
        $this->configuration = $configuration;
        $this->transport     = $transport ?? new WpHttpTransport($logger);
        $this->mapper        = $mapper ?? new DeliveryApiResponseMapper($logger);
        $this->clock         = $clock ?? new SystemClock();
    }

    public function quote(QuoteRequest $request): DeliveryQuote
    {
        $rawRequest = $request;
        $payload    = DeliveryApiPayloadSerializer::quote($rawRequest);
        $scope      = $rawRequest->getScope();
        $scopeSeed  = [
            'package_key'                 => $scope->getPackageKey(),
            'shipping_method_instance_id' => $scope->getShippingMethodInstanceId(),
            'destination_fingerprint'     => hash('sha256', $rawRequest->getDestinationFingerprint()),
        ];
        $request    = null;
        $endpoint   = self::ENDPOINT_QUOTE;
        $response   = $this->send('POST', $endpoint, $payload);

        $outcome  = $this->mapper->quoteOutcome(
            $response,
            $endpoint,
            $this->quoteIdentitySeed($payload, $response, $scopeSeed),
            $this->clock->now()->modify('+' . $this->configuration->getQuoteCacheTtl() . ' seconds'),
        );
        $response = [];
        if (null !== $outcome['error_code'] || ! $outcome['quote'] instanceof DeliveryQuote) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::transport($endpoint, $outcome['error_code'] ?? 'invalid_quote');
        }

        return $outcome['quote'];
    }

    public function createOffer(CreateShipmentRequest $request): Offer
    {
        $rawRequest = $request;
        $payload    = DeliveryApiPayloadSerializer::create($rawRequest);
        $request    = null;
        $endpoint   = self::ENDPOINT_CREATE;
        $response   = $this->send('POST', $endpoint, $payload);

        return $this->mapper->offer(
            $response,
            $endpoint,
        );
    }

    public function confirmOffer(ConfirmShipmentRequest $request): ConfirmedShipment
    {
        $endpoint = self::ENDPOINT_CONFIRM;
        $payload  = DeliveryApiPayloadSerializer::confirm($request);
        $request  = null;

        return $this->mapper->confirmedShipment(
            $this->send(
                'POST',
                $endpoint,
                $payload,
            ),
            $endpoint,
        );
    }

    public function getRequestHistory(string $requestId): ShipmentStatus
    {
        $wireEndpoint = self::queryEndpoint(
            self::ENDPOINT_HISTORY,
            'request_id',
            self::requiredId($requestId, self::ENDPOINT_HISTORY, 'history'),
        );
        $requestId    = '';

        return $this->mapper->history(
            $this->send('GET', $wireEndpoint, [], self::ENDPOINT_HISTORY),
            self::ENDPOINT_HISTORY,
        );
    }

    public function getRequestInfo(string $requestId): ShipmentTrackingInfo
    {
        $wireEndpoint = self::queryEndpoint(
            self::ENDPOINT_INFO,
            'request_id',
            self::requiredId($requestId, self::ENDPOINT_INFO, 'info'),
        );
        $requestId    = '';

        return $this->mapper->requestInfo(
            $this->send('GET', $wireEndpoint, [], self::ENDPOINT_INFO),
            self::ENDPOINT_INFO,
        );
    }

    public function cancelRequest(string $requestId): CancellationAccepted
    {
        $acceptedId = self::requiredId($requestId, self::ENDPOINT_CANCEL, 'cancel');
        $endpoint   = self::ENDPOINT_CANCEL;
        $payload    = DeliveryApiPayloadSerializer::cancel($acceptedId);
        $requestId  = '';
        $response   = $this->send('POST', $endpoint, $payload);

        return $this->mapper->cancellation(
            $response,
            $acceptedId,
            $endpoint,
        );
    }

    public function reconcileByOperatorRequestId(string $operatorRequestId): ReconciliationResult
    {
        $wireEndpoint = self::queryEndpoint(
            self::ENDPOINT_INFO,
            'request_code',
            self::requiredId($operatorRequestId, self::ENDPOINT_INFO, 'reconciliation'),
        );

        try {
            $payload = $this->send('GET', $wireEndpoint, [], self::ENDPOINT_INFO);
        } catch (DeliveryApiHttpException $exception) {
            if (404 === $exception->getStatusCode()) {
                return ReconciliationResult::notFound();
            }
            throw $exception;
        }
        return $this->mapper->reconciliation($payload, $operatorRequestId);
    }

    /** @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function send(
        string $method,
        string $endpoint,
        array $payload,
        ?string $diagnosticEndpoint = null
    ): array {
        $wireEndpoint       = $endpoint;
        $endpoint           = $diagnosticEndpoint ?? $endpoint;
        $diagnosticEndpoint = null;
        try {
            $body = 'GET' === $method ? '' : json_encode($payload, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            $payload = [];
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::transport($endpoint, 'request_serialization');
        }

        $headers = [
            'Accept'        => 'application/json',
            'Content-Type'  => 'application/json',
            'Authorization' => 'Bearer ' . $this->configuration->getToken(),
        ];
        $payload = [];

        $request      = new HttpRequest(
            $method,
            rtrim($this->configuration->getBaseUrl(), '/') . $wireEndpoint,
            $headers,
            (string) $body,
            $this->configuration->getTimeout(),
            $this->configuration->getConnectTimeout(),
        );
        $wireEndpoint = '';
        $headers      = [];
        $body         = '';
        $response     = $this->transport->request($request);
        if (200 > $response->getStatusCode() || 299 < $response->getStatusCode()) {
            if (self::ENDPOINT_CONFIRM === $endpoint) {
                $reason = $this->mapper->confirmationRejection($response->getBody(), $response->getStatusCode());
                if (null !== $reason) {
                    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Reason is a fixed internal code.
                    throw new ConfirmationRejected($reason);
                }
            }
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::http($endpoint, $response->getStatusCode());
        }
        return $this->mapper->decode($response->getBody(), $endpoint);
    }

    private static function queryEndpoint(string $endpoint, string $key, string $value): string
    {
        return $endpoint . '?' . rawurlencode($key) . '=' . rawurlencode($value);
    }

    /** @param array<string, mixed> $requestPayload
     * @param array<string, mixed> $responsePayload
     * @param array<string, mixed> $scopeSeed
     */
    private function quoteIdentitySeed(array $requestPayload, array $responsePayload, array $scopeSeed): string
    {
        $identity = [
            'contract'            => 'adr-002-v1',
            'contour'             => $this->configuration->getEnvironment(),
            'account_fingerprint' => $this->configuration->getAccountFingerprint(),
            'scope'               => self::canonicalize($scopeSeed),
            'request'             => self::canonicalize($requestPayload),
            'response'            => self::canonicalize($responsePayload),
        ];

        $encoded = (string) json_encode($identity, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return hash('sha256', $encoded);
    }

    /** @param mixed $value
     * @return mixed
     */
    private static function canonicalize($value)
    {
        if (! is_array($value)) {
            return $value;
        }

        $normalized = [];
        foreach ($value as $key => $item) {
            $normalized[ $key ] = self::canonicalize($item);
        }
        if (array_keys($normalized) !== range(0, count($normalized) - 1)) {
            ksort($normalized);
        }

        return $normalized;
    }

    private static function requiredId(string $id, string $endpoint, string $operation): string
    {
        $id = trim($id);
        if ('' === $id) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::api($endpoint, 'missing_' . $operation . '_request_id');
        }

        return $id;
    }
}
