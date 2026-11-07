<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Warehouse\Dropoff;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Domain\Model\Warehouse;

/** Safe result of one explicit, current provider revalidation. */
final class MerchantDropoffReadinessResult
{
    public const UNASSIGNED = 'unassigned';
    public const READY = 'ready';
    public const STALE_RESET = 'stale_reset';
    public const TEMPORARY_FAILURE = 'temporary_failure';

    /** @var string */ private $status;
    /** @var Warehouse */ private $warehouse;

    public function __construct(string $status, Warehouse $warehouse)
    {
        if (! in_array($status, self::statuses(), true)) {
            throw new InvalidArgumentException('Merchant drop-off readiness status is invalid.');
        }
        if (self::READY === $status && null === $warehouse->getDropoffPointId()) {
            throw new InvalidArgumentException('A ready warehouse requires a drop-off assignment.');
        }
        if (self::STALE_RESET === $status && null !== $warehouse->getDropoffPointId()) {
            throw new InvalidArgumentException('A stale assignment must be cleared before reporting it.');
        }
        $this->status = $status;
        $this->warehouse = $warehouse;
    }

    public function status(): string
    {
        return $this->status;
    }

    public function warehouse(): Warehouse
    {
        return $this->warehouse;
    }

    public function isReady(): bool
    {
        return self::READY === $this->status;
    }

    public function assignmentWasReset(): bool
    {
        return self::STALE_RESET === $this->status;
    }

    /** @return string[] */
    private static function statuses(): array
    {
        return [ self::UNASSIGNED, self::READY, self::STALE_RESET, self::TEMPORARY_FAILURE ];
    }
}
