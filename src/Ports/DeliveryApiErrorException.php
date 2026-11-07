<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Ports;

/** A successful HTTP response contained an application-level API error. */
class DeliveryApiErrorException extends DeliveryApiException
{
    /** @var string */
    private $apiCode;

    public function __construct(string $endpoint, string $apiCode = 'api_error')
    {
        $this->apiCode = self::safeCode($apiCode);
        parent::__construct('Delivery API application error for ' . $endpoint . '.', $endpoint);
    }

    public function getApiCode(): string
    {
        return $this->apiCode;
    }

    private static function safeCode(string $code): string
    {
        $normalized = preg_replace('/[^A-Za-z0-9_.-]/', '_', $code);

        return '' === $normalized ? 'api_error' : (string) $normalized;
    }
}
