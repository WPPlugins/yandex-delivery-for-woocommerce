<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\ValueObject;

use InvalidArgumentException;

/**
 * An amount in integer RUB minor units (kopecks).
 */
final class MoneyRUB
{
    /**
     * @var int
     */
    private $minorUnits;

    private function __construct(int $minorUnits)
    {
        if (0 > $minorUnits) {
            throw new InvalidArgumentException('Money amount cannot be negative.');
        }

        $this->minorUnits = $minorUnits;
    }

    public static function fromMinorUnits(int $minorUnits): self
    {
        return new self($minorUnits);
    }

    public static function zero(): self
    {
        return new self(0);
    }

    public function getMinorUnits(): int
    {
        return $this->minorUnits;
    }

    public function getCurrency(): string
    {
        return 'RUB';
    }

    public function add(self $amount): self
    {
        return new self($this->minorUnits + $amount->minorUnits);
    }

    public function equals(self $amount): bool
    {
        return $this->minorUnits === $amount->minorUnits;
    }
}
