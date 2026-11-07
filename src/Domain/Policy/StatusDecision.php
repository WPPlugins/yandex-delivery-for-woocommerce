<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Policy;

use InvalidArgumentException;

/**
 * Core decision for applying a terminal delivery outcome to an order.
 */
final class StatusDecision
{
    public const NO_CHANGE        = 'NO_CHANGE';
    public const CANCEL_ORDER     = 'CANCEL_ORDER';
    public const SET_ORDER_STATUS = 'SET_ORDER_STATUS';

    /** @var string */
    private $action;

    /** @var string|null */
    private $targetStatus;

    private function __construct(string $action, ?string $targetStatus)
    {
        if (! in_array($action, self::actions(), true)) {
            throw new InvalidArgumentException('Unknown status action.');
        }

        if (self::SET_ORDER_STATUS === $action && (null === $targetStatus || '' === $targetStatus)) {
            throw new InvalidArgumentException('Target status is required.');
        }

        $this->action       = $action;
        $this->targetStatus = $targetStatus;
    }

    public static function noChange(): self
    {
        return new self(self::NO_CHANGE, null);
    }

    public static function cancelOrder(): self
    {
        return new self(self::CANCEL_ORDER, null);
    }

    public static function setOrderStatus(string $targetStatus): self
    {
        return new self(self::SET_ORDER_STATUS, $targetStatus);
    }

    public function getAction(): string
    {
        return $this->action;
    }

    public function getTargetStatus(): ?string
    {
        return $this->targetStatus;
    }

    /** @return string[] */
    private static function actions(): array
    {
        return [ self::NO_CHANGE, self::CANCEL_ORDER, self::SET_ORDER_STATUS ];
    }
}
