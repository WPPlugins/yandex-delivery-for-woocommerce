<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http;

use InvalidArgumentException;

/**
 * Minimal response representation shared by the WordPress and fake transports.
 */
final class HttpResponse
{
    /** @var int */
    private $statusCode;

    /** @var string */
    private $body;

    /** @var array<string, string> */
    private $headers;

    /**
     * @param array<string, string> $headers
     */
    public function __construct(int $statusCode, string $body, array $headers = [])
    {
        if (0 >= $statusCode) {
            throw new InvalidArgumentException('HTTP response status is required.');
        }

        $this->statusCode = $statusCode;
        $this->body       = $body;
        $this->headers    = $headers;
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    public function getBody(): string
    {
        return $this->body;
    }

    /** @return array<string, string> */
    public function getHeaders(): array
    {
        return $this->headers;
    }
}
