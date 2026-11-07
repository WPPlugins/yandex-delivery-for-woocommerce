<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http;

use InvalidArgumentException;

/**
 * WordPress-independent request passed to an HTTP transport.
 */
final class HttpRequest
{
    /** @var string */
    private $method;

    /** @var string */
    private $url;

    /** @var array<string, string> */
    private $headers;

    /** @var string */
    private $body;

    /** @var int */
    private $timeout;

    /** @var int */
    private $connectTimeout;

    /** @var int|null */
    private $maxResponseBytes;

    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        string $method,
        string $url,
        array $headers,
        string $body,
        int $timeout,
        ?int $connectTimeout = null,
        ?int $maxResponseBytes = null
    ) {
        $rawHeaders = $headers;
        $rawBody    = $body;
        $headers    = [];
        $body       = '';
        $method     = strtoupper($method);
        if (! in_array($method, [ 'GET', 'POST' ], true)) {
            throw new InvalidArgumentException('Delivery API supports only GET and POST requests.');
        }

        if (
            '' === $url
            || 0 >= $timeout
            || (null !== $connectTimeout && 0 >= $connectTimeout)
            || (null !== $maxResponseBytes && 0 >= $maxResponseBytes)
        ) {
            throw new InvalidArgumentException('HTTP request URL and timeout are required.');
        }

        $connectTimeout = $connectTimeout ?? $timeout;
        if ($connectTimeout > $timeout) {
            throw new InvalidArgumentException('HTTP connect timeout cannot exceed request timeout.');
        }

        $this->method         = $method;
        $this->url            = $url;
        $this->headers        = $rawHeaders;
        $this->body           = $rawBody;
        $this->timeout        = $timeout;
        $this->connectTimeout = $connectTimeout;
        $this->maxResponseBytes = $maxResponseBytes;
    }

    public function getMethod(): string
    {
        return $this->method;
    }

    public function getUrl(): string
    {
        return $this->url;
    }

    /** @return array<string, string> */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    public function getBody(): string
    {
        return $this->body;
    }

    public function getTimeout(): int
    {
        return $this->timeout;
    }

    public function getConnectTimeout(): int
    {
        return $this->connectTimeout;
    }

    public function getMaxResponseBytes(): ?int
    {
        return $this->maxResponseBytes;
    }

    /** Remove request data before an exception captures this shared object. */
    public function redactSensitiveData(): void
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- This transport DTO also runs without WordPress.
        $path          = parse_url($this->url, PHP_URL_PATH);
        $this->url     = is_string($path) && '' !== $path ? $path : '/';
        $this->headers = [];
        $this->body    = '';
    }
}
