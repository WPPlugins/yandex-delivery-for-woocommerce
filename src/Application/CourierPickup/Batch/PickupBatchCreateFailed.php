<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\CourierPickup\Batch;

use RuntimeException;
use Throwable;

/** Preserves local identity when the provider result becomes uncertain. */
final class PickupBatchCreateFailed extends RuntimeException
{
    /** @var string */ private $operatorRequestId;

    public function __construct(string $operatorRequestId, Throwable $previous)
    {
        parent::__construct('Pickup batch create did not complete.', 0, $previous);
        $this->operatorRequestId = $operatorRequestId;
    }

    public function operatorRequestId(): string
    {
        return $this->operatorRequestId;
    }
}
