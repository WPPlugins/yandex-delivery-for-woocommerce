<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Model;

use InvalidArgumentException;

/**
 * Persisted state of a merchant courier pickup call.
 */
final class CourierPickupState
{
    public const NEW       = 'NEW';
    public const CALL_SENT = 'CALL_SENT';
    public const ACTIVE    = 'ACTIVE';
    public const CANCEL_SENT = 'CANCEL_SENT';
    public const CANCELLED = 'CANCELLED';
    public const COMPLETED = 'COMPLETED';

    /** @var string */
    private $value;

    private function __construct(string $value)
    {
        if (! in_array($value, self::values(), true)) {
            throw new InvalidArgumentException('Unknown courier pickup state.');
        }

        $this->value = $value;
    }

    public static function fromString(string $value): self
    {
        return new self($value);
    }

    public function getValue(): string
    {
        return $this->value;
    }

    public function isTerminal(): bool
    {
        return in_array($this->value, [ self::CANCELLED, self::COMPLETED ], true);
    }

    /**
     * State changes are intentionally kept here so every caller has the same
     * answer about whether a provider mutation may be attempted.
     */
    public function transitionTo(self $next): self
    {
        $allowed = [
            self::NEW         => [ self::CALL_SENT, self::CANCELLED ],
            self::CALL_SENT   => [ self::ACTIVE ],
            self::ACTIVE      => [ self::CANCEL_SENT, self::CANCELLED, self::COMPLETED ],
            self::CANCEL_SENT => [ self::CANCELLED, self::COMPLETED ],
        ];

        if (! isset($allowed[ $this->value ]) || ! in_array($next->value, $allowed[ $this->value ], true)) {
            throw new \LogicException('Invalid courier pickup state transition.');
        }

        return $next;
    }

    /**
     * @return string[]
     */
    private static function values(): array
    {
        return [ self::NEW, self::CALL_SENT, self::ACTIVE, self::CANCEL_SENT, self::CANCELLED, self::COMPLETED ];
    }
}
