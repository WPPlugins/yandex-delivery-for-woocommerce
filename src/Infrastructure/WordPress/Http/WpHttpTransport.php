<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http;

use Throwable;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Logging\WooCommerceErrorLogger;
use Yandex\Delivery\WooCommerce\Ports\ErrorLogger;

/**
 * WordPress HTTP transport. It never logs or includes request headers in an
 * exception, keeping Bearer tokens outside diagnostics and error messages.
 */
final class WpHttpTransport implements HttpTransport
{
    /** @var ErrorLogger */
    private $logger;

    public function __construct(?ErrorLogger $logger = null)
    {
        $this->logger = $logger ?? new WooCommerceErrorLogger();
    }

    public function request(HttpRequest $request): HttpResponse
    {
        $connectTimeoutHook = $this->registerCurlConnectTimeoutHook($request->getConnectTimeout());
        $options             = [
            'method'      => $request->getMethod(),
            'headers'     => $request->getHeaders(),
            'body'        => $request->getBody(),
            'timeout'     => $request->getTimeout(),
            'redirection' => 0,
            'data_format' => 'body',
        ];
        $maxResponseBytes     = $request->getMaxResponseBytes();
        if (null !== $maxResponseBytes) {
            $options['limit_response_size'] = $maxResponseBytes + 1;
        }

        try {
            $response = wp_remote_request(
                $request->getUrl(),
                $options,
            );
        } catch (Throwable $exception) {
            $request->redactSensitiveData();
            $this->report('provider_transport.exception', 'request', $exception);
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::transport(self::pathFromUrl($request->getUrl()));
        } finally {
            $this->removeCurlConnectTimeoutHook($connectTimeoutHook);
        }

        if (is_wp_error($response)) {
            $request->redactSensitiveData();
            $this->report('provider_transport.request_failed', 'request');
            $errorCode = 'transport_error';
            if (is_object($response) && method_exists($response, 'get_error_code')) {
                $errorCode = (string) $response->get_error_code();
            }
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::transport(self::pathFromUrl($request->getUrl()), $errorCode);
        }

        if (! is_array($response)) {
            $request->redactSensitiveData();
            $this->report('provider_transport.invalid_response', 'request');
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::transport(self::pathFromUrl($request->getUrl()), 'invalid_response');
        }

        $statusCode = wp_remote_retrieve_response_code($response);
        $body       = wp_remote_retrieve_body($response);

        if (! is_int($statusCode) || 0 >= $statusCode) {
            $request->redactSensitiveData();
            $this->report('provider_transport.invalid_status', 'request');
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapper returns a typed API exception, not an HTML response.
            throw DeliveryApiErrorMapper::transport(self::pathFromUrl($request->getUrl()), 'invalid_response');
        }

        return new HttpResponse(
            $statusCode,
            (string) $body,
            self::normalizeHeaders(wp_remote_retrieve_headers($response)),
        );
    }

    /**
     * Header implementations differ between WordPress HTTP backends. Keep the
     * boundary stable for consumers by lower-casing names and scalarizing values.
     *
     * @param mixed $headers
     * @return array<string, string>
     */
    private static function normalizeHeaders($headers): array
    {
        if (is_object($headers) && method_exists($headers, 'getAll')) {
            $headers = $headers->getAll();
        }
        if (! is_array($headers)) {
            return [];
        }

        $normalized = [];
        foreach ($headers as $name => $value) {
            $name = strtolower(trim((string) $name));
            if ('' === $name) {
                continue;
            }
            if (is_array($value)) {
                $value = implode(',', array_map('strval', $value));
            }
            if (is_scalar($value) || (is_object($value) && method_exists($value, '__toString'))) {
                $normalized[ $name ] = trim((string) $value);
            }
        }

        return $normalized;
    }

    /**
     * WordPress exposes the overall timeout as a request argument. Its cURL
     * hook is the supported way to apply a separate connection timeout.
     *
     * @return callable|null
     */
    private function registerCurlConnectTimeoutHook(int $connectTimeout): ?callable
    {
        if (! function_exists('curl_setopt') || ! defined('CURLOPT_CONNECTTIMEOUT')) {
            return null;
        }

        $hook = static function ($handle) use ($connectTimeout): void {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- Configure the WordPress HTTP API handle via http_api_curl; no separate cURL request is made.
            curl_setopt($handle, CURLOPT_CONNECTTIMEOUT, $connectTimeout);
        };
        add_action('http_api_curl', $hook, 10, 3);

        return $hook;
    }

    /** @param callable|null $hook */
    private function removeCurlConnectTimeoutHook(?callable $hook): void
    {
        if (null !== $hook) {
            remove_action('http_api_curl', $hook, 10);
        }
    }

    private static function pathFromUrl(string $url): string
    {
        $path = wp_parse_url($url, PHP_URL_PATH);

        return is_string($path) && '' !== $path ? $path : '/';
    }

    private function report(string $code, string $operation, ?Throwable $failure = null): void
    {
        $context = [
            'component' => 'provider_transport',
            'operation' => $operation,
        ];
        if (null !== $failure) {
            $context['failure_type'] = get_class($failure);
        }
        try {
            $this->logger->error($code, $context);
        } catch (Throwable $loggingFailure) {
        }
    }
}
