<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\PickupPoint;

use InvalidArgumentException;
use stdClass;
use Throwable;
use Yandex\Delivery\WooCommerce\Domain\Dto\PickupPoint\LocationVariant;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\DeliveryApiConfiguration;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\DeliveryApiErrorMapper;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\HttpRequest;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\HttpTransport;
use Yandex\Delivery\WooCommerce\Ports\LocationApi;
use Yandex\Delivery\WooCommerce\Security\Input\PlainTextIdentifier;

/** Official /location/detect contract: location -> variants[{geo_id, address}]. */
final class WpLocationApi implements LocationApi
{
    private const ENDPOINT = '/location/detect';
    private const MAX_RESPONSE_BYTES = 262144;

    /** @var DeliveryApiConfiguration */ private $configuration;
    /** @var HttpTransport */ private $transport;

    public function __construct(DeliveryApiConfiguration $configuration, HttpTransport $transport)
    {
        $this->configuration = $configuration;
        $this->transport = $transport;
    }

    /** @return LocationVariant[] */
    public function detectLocations(string $location): array
    {
        $location = trim($location);
        if ('' === $location || ! PlainTextIdentifier::isValid($location, 191)) {
            throw new InvalidArgumentException('A city search fragment is required.');
        }
        $response = $this->transport->request(new HttpRequest(
            'POST',
            rtrim($this->configuration->getBaseUrl(), '/') . self::ENDPOINT,
            [
                'Authorization' => 'Bearer ' . $this->configuration->getToken(),
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ],
            json_encode(['location' => $location], JSON_THROW_ON_ERROR),
            $this->configuration->getTimeout(),
            $this->configuration->getConnectTimeout(),
            self::MAX_RESPONSE_BYTES,
        ));
        if (200 > $response->getStatusCode() || 299 < $response->getStatusCode()) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Typed API error, not HTML output.
            throw DeliveryApiErrorMapper::http(self::ENDPOINT, $response->getStatusCode());
        }
        if (strlen($response->getBody()) > self::MAX_RESPONSE_BYTES) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Typed API error, not HTML output.
            throw DeliveryApiErrorMapper::transport(self::ENDPOINT, 'response_too_large');
        }
        try {
            $payload = json_decode($response->getBody(), false, 512, JSON_THROW_ON_ERROR);
            if (! $payload instanceof stdClass || ! isset($payload->variants) || ! is_array($payload->variants)) {
                throw new InvalidArgumentException('Invalid location response.');
            }
            $variants = [];
            foreach ($payload->variants as $variant) {
                if (
                    ! $variant instanceof stdClass || ! isset($variant->geo_id, $variant->address)
                    || ! is_int($variant->geo_id) || ! is_string($variant->address)
                ) {
                    throw new InvalidArgumentException('Invalid location variant.');
                }
                $variants[] = new LocationVariant($variant->geo_id, $variant->address);
            }
            return $variants;
        } catch (Throwable $exception) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Typed API error, not HTML output.
            throw DeliveryApiErrorMapper::transport(self::ENDPOINT, 'invalid_payload');
        }
    }
}
