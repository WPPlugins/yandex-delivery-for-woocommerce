<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Document;

/** A response is binary data and headers, never a public file address. */
final class DocumentDownloadResponse
{
    /** @var int */
    private $statusCode;
    /** @var array<string, string> */
    private $headers;
    /** @var string */
    private $body;

    /** @param array<string, string> $headers */
    public function __construct(int $statusCode, array $headers = [], string $body = '')
    {
        $this->statusCode = $statusCode;
        $this->headers    = $headers;
        $this->body       = $body;
    }

    public function statusCode(): int
    {
        return $this->statusCode;
    }
    /** @return array<string, string> */
    public function headers(): array
    {
        return $this->headers;
    }
    public function body(): string
    {
        return $this->body;
    }
}
