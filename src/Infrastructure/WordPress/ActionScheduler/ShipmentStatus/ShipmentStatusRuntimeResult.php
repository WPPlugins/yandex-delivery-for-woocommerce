<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\ActionScheduler\ShipmentStatus;

use InvalidArgumentException;

/** Value returned by the status worker without exposing provider failures. */
final class ShipmentStatusRuntimeResult
{
    public const UPDATED   = 'updated';
    public const TERMINAL  = 'terminal';
    public const NOT_DUE   = 'not_due';
    public const NOT_FOUND = 'not_found';
    public const CONFLICT  = 'conflict';
    public const FAILED    = 'failed';

    /** @var string */
    private $status;

    /** @var string|null */
    private $errorCode;

    public function __construct(string $status, ?string $errorCode = null)
    {
        if (
            ! in_array(
                $status,
                [
                    self::UPDATED, self::TERMINAL, self::NOT_DUE, self::NOT_FOUND, self::CONFLICT, self::FAILED,
                ],
                true,
            )
        ) {
            throw new InvalidArgumentException('Unknown shipment status runtime result.');
        }
        if (self::FAILED !== $status && self::CONFLICT !== $status && null !== $errorCode) {
            throw new InvalidArgumentException('Only failed or conflict results can carry an error code.');
        }

        $this->status    = $status;
        $this->errorCode = $errorCode;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getErrorCode(): ?string
    {
        return $this->errorCode;
    }
}
