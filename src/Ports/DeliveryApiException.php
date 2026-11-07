<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Ports;

use RuntimeException;

/** Adapter-independent base failure for DeliveryApi calls. */
abstract class DeliveryApiException extends RuntimeException
{
    /** @var string */
    private $endpoint;

    protected function __construct(string $message, string $endpoint)
    {
        parent::__construct($message);
        $this->endpoint = $endpoint;
    }

    public function getEndpoint(): string
    {
        return $this->endpoint;
    }
}
