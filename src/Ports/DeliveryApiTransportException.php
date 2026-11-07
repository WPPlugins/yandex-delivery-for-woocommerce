<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Ports;

/** The request could not reach the Delivery API or its response was unusable. */
class DeliveryApiTransportException extends DeliveryApiException
{
    /** @var string */
    private $errorCode;

    public function __construct(string $endpoint, string $errorCode = 'transport_error')
    {
        $this->errorCode = self::safeCode($errorCode);
        parent::__construct('Delivery API transport error for ' . $endpoint . '.', $endpoint);
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    private static function safeCode(string $code): string
    {
        $normalized = preg_replace('/[^A-Za-z0-9_.-]/', '_', $code);

        return '' === $normalized ? 'transport_error' : (string) $normalized;
    }
}
