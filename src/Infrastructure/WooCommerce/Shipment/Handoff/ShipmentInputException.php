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
    public function logReason(): string
    {
        return in_array($this->errorCode, ShipmentInputRuntime::SAFE_ERROR_CODES, true)
            ? $this->errorCode
            : 'input_rejected';
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }
}
