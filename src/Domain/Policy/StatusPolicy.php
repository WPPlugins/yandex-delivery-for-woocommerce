<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Policy;

use InvalidArgumentException;

/**
 * Maps normalized terminal delivery outcomes to configured order decisions.
 */
final class StatusPolicy
{
    public const DELIVERED = 'DELIVERED';
    public const RETURNED  = 'RETURNED';
    public const CANCELLED = 'CANCELLED';

    /** @var StatusDecision */
    private $delivered;

    /** @var StatusDecision */
    private $returned;

    /** @var StatusDecision */
    private $cancelled;

    public function __construct(
        StatusDecision $delivered,
        StatusDecision $returned,
        StatusDecision $cancelled
    ) {
        $this->delivered = $delivered;
        $this->returned  = $returned;
        $this->cancelled = $cancelled;
    }

    public function decide(string $outcome): StatusDecision
    {
        if (self::DELIVERED === $outcome) {
            return $this->delivered;
        }

        if (self::RETURNED === $outcome) {
            return $this->returned;
        }

        if (self::CANCELLED === $outcome) {
            return $this->cancelled;
        }

        throw new InvalidArgumentException('Unknown terminal delivery outcome.');
    }
}
