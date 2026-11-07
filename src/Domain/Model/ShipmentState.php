<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Model;

use InvalidArgumentException;
use LogicException;

/**
 * Persisted create/confirm lifecycle state.
 */
final class ShipmentState
{
    public const NEW            = 'NEW';
    public const CREATE_SENT    = 'CREATE_SENT';
    public const OFFER_RECEIVED = 'OFFER_RECEIVED';
    public const CONFIRM_SENT   = 'CONFIRM_SENT';
    public const CONFIRMED      = 'CONFIRMED';
    public const MANUAL_ACTION_REQUIRED = 'MANUAL_ACTION_REQUIRED';

    /** @var string */
    private $value;

    private function __construct(string $value)
    {
        if (! in_array($value, self::values(), true)) {
            throw new InvalidArgumentException('Unknown shipment state.');
        }

        $this->value = $value;
    }

    public static function fromString(string $value): self
    {
        return new self($value);
    }

    public static function initial(): self
    {
        return new self(self::NEW);
    }

    public function getValue(): string
    {
        return $this->value;
    }

    public function isConfirmed(): bool
    {
        return self::CONFIRMED === $this->value;
    }

    /**
     * A manual-action state is terminal for automated workers. A later
     * operator decision must be recorded as a new, evidenced action rather
     * than being inferred from a retried request.
     */
    public function requiresManualAction(): bool
    {
        return self::MANUAL_ACTION_REQUIRED === $this->value;
    }

    public function isTerminal(): bool
    {
        return $this->isConfirmed() || $this->requiresManualAction();
    }

    public function transitionTo(self $next): self
    {
        $allowed = [
            self::NEW            => self::CREATE_SENT,
            self::CREATE_SENT    => self::OFFER_RECEIVED,
            self::OFFER_RECEIVED => self::CONFIRM_SENT,
            self::CONFIRM_SENT   => self::CONFIRMED,
        ];

        if (! $this->isTerminal() && self::MANUAL_ACTION_REQUIRED === $next->value) {
            return $next;
        }

        if (! isset($allowed[ $this->value ]) || $allowed[ $this->value ] !== $next->value) {
            throw new LogicException('Invalid shipment state transition.');
        }

        return $next;
    }

    /**
     * @return string[]
     */
    private static function values(): array
    {
        return [
            self::NEW,
            self::CREATE_SENT,
            self::OFFER_RECEIVED,
            self::CONFIRM_SENT,
            self::CONFIRMED,
            self::MANUAL_ACTION_REQUIRED,
        ];
    }
}
