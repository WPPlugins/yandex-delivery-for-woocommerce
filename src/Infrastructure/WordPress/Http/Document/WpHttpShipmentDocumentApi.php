<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\Document;

use JsonException;
use Yandex\Delivery\WooCommerce\Domain\Dto\Document\DocumentPayload;
use Yandex\Delivery\WooCommerce\Domain\Dto\Document\HandoverActRequest;
use Yandex\Delivery\WooCommerce\Domain\Dto\Document\LabelDocumentRequest;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\DeliveryApiConfiguration;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\DeliveryApiErrorMapper;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\HttpRequest;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\HttpResponse;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\HttpTransport;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\WpHttpTransport;
use Yandex\Delivery\WooCommerce\Ports\ShipmentDocumentApi;

/** Safe in-memory document fetcher; it never produces a public or temporary URL. */
final class WpHttpShipmentDocumentApi implements ShipmentDocumentApi
{
    public const MAX_DOCUMENT_BYTES = 10485760;

    private const ENDPOINT_LABELS       = '/request/generate-labels';
    private const ENDPOINT_HANDOVER_ACT = '/request/get-handover-act?editable_format=false';

    /** @var DeliveryApiConfiguration */
    private $configuration;

    /** @var HttpTransport */
    private $transport;

    public function __construct(DeliveryApiConfiguration $configuration, ?HttpTransport $transport = null)
    {
        $this->configuration = $configuration;
        $this->transport     = $transport ?? new WpHttpTransport();
    }

    public function fetchLabels(LabelDocumentRequest $request): DocumentPayload
    {
        return $this->fetch(
            self::ENDPOINT_LABELS,
            [
                'request_ids'   => $request->getRequestIds(),
                'generate_type' => $request->getGenerateType(),
                'label_size_mm' => $request->getLabelSize(),
                'language'      => 'ru',
            ],
            'yandex-labels.pdf',
        );
    }

    public function fetchHandoverAct(HandoverActRequest $request): DocumentPayload
    {
        $payload = [];
        if ([] !== $request->getRequestIds()) {
            $payload['request_ids'] = $request->getRequestIds();
        }
        if ([] !== $request->getRequestCodes()) {
            $payload['request_codes'] = $request->getRequestCodes();
        }

        return $this->fetch(
            self::ENDPOINT_HANDOVER_ACT,
            $payload,
            'yandex-handover-act.pdf',
        );
    }

    /** @param array<string, mixed> $payload */
    private function fetch(string $endpoint, array $payload, string $filename): DocumentPayload
    {
        try {
            $body = json_encode($payload, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::transport($endpoint, 'request_serialization');
        }
        $payload = [];

        $response = $this->transport->request(
            new HttpRequest(
                'POST',
                rtrim($this->configuration->getBaseUrl(), '/') . $endpoint,
                [
                    'Accept'        => 'application/pdf',
                    'Content-Type'  => 'application/json',
                    'Authorization' => 'Bearer ' . $this->configuration->getToken(),
                ],
                (string) $body,
                $this->configuration->getTimeout(),
                $this->configuration->getConnectTimeout(),
                self::MAX_DOCUMENT_BYTES,
            ),
        );
        $body = '';

        return $this->documentPayload($response, $endpoint, $filename);
    }

    private function documentPayload(HttpResponse $response, string $endpoint, string $filename): DocumentPayload
    {
        if (200 !== $response->getStatusCode()) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::http($endpoint, $response->getStatusCode());
        }

        $headers      = $response->getHeaders();
        $contentType  = self::mimeType($headers);
        $declaredSize = self::declaredSize($headers, $endpoint);
        $body         = $response->getBody();
        $actualSize   = strlen($body);
        if (
            'application/pdf' !== $contentType
            || self::MAX_DOCUMENT_BYTES < $actualSize
            || (null !== $declaredSize && $declaredSize !== $actualSize)
            || 0 !== strpos($body, '%PDF-')
        ) {
            $body = '';
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::api($endpoint, 'invalid_document_response');
        }

        return new DocumentPayload($body, $contentType, $filename, $declaredSize);
    }

    /** @param array<string, string> $headers */
    private static function mimeType(array $headers): string
    {
        $contentType = self::header($headers, 'content-type');
        if (null === $contentType) {
            return '';
        }

        return strtolower(trim(explode(';', $contentType, 2)[0]));
    }

    /** @param array<string, string> $headers */
    private static function declaredSize(array $headers, string $endpoint): ?int
    {
        $value = self::header($headers, 'content-length');
        if (null === $value) {
            return null;
        }
        $value = trim($value);
        if ('' === $value || ! ctype_digit($value) || self::MAX_DOCUMENT_BYTES < (int) $value) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::api($endpoint, 'invalid_document_response');
        }

        return (int) $value;
    }

    /** @param array<string, string> $headers */
    private static function header(array $headers, string $name): ?string
    {
        $name = strtolower($name);
        foreach ($headers as $headerName => $value) {
            if (strtolower($headerName) === $name) {
                return $value;
            }
        }

        return null;
    }
}
