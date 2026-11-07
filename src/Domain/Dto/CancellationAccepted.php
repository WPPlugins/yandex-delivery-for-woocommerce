<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Dto;

use InvalidArgumentException;

/** Result of POST /request/cancel; it is not a terminal shipment status. */
final class CancellationAccepted
{
    /** @var string */
    private $requestId;

    public function __construct(string $requestId)
    {
        if ('' === trim($requestId)) {
            throw new InvalidArgumentException('Cancellation request ID is required.');
        }

        $this->requestId = $requestId;
    }

    public function isAccepted(): bool
    {
        return true;
    }

    public function getRequestId(): string
    {
        return $this->requestId;
    }
}
