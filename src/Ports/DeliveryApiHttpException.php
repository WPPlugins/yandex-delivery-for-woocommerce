<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Ports;

/** The API returned a non-success HTTP status. */
class DeliveryApiHttpException extends DeliveryApiException
{
    /** @var int */
    private $statusCode;

    public function __construct(string $endpoint, int $statusCode)
    {
        $this->statusCode = $statusCode;
        parent::__construct('Delivery API returned HTTP status ' . $statusCode . ' for ' . $endpoint . '.', $endpoint);
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }
}
