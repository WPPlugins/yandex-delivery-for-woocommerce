<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Shipment\Cancel;

use RuntimeException;

final class ShipmentCancellationException extends RuntimeException
{
    /** @var string */ private $errorCode;
    public function __construct(string $errorCode, ?\Throwable $previous = null)
    {
        $this->errorCode = $errorCode;
        parent::__construct($errorCode, 0, $previous);
    }
    public function getErrorCode(): string
    {
        return $this->errorCode;
    }
}
