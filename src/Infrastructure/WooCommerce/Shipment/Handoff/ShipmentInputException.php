<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Shipment\Handoff;

use RuntimeException;

/** Safe failure for the worker boundary; no database or Woo detail is exposed. */
final class ShipmentInputException extends RuntimeException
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
