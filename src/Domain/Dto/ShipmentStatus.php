<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Dto;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\ProviderStatus;

/**
 * Normalized current logistics status returned through the core port.
 */
final class ShipmentStatus
{
    /** @var ProviderStatus|null */
    private $value;

    /** @var bool */
    private $terminal;

    /** @var ProviderStatus[] */
    private $history;

    /** @param string[] $history */
    public function __construct(?string $value, bool $terminal, array $history = [])
    {
        if (null === $value && ($terminal || [] !== $history)) {
            throw new InvalidArgumentException('Shipment status is required for an observed history.');
        }

        $this->value    = null === $value ? null : ProviderStatus::fromRaw($value);
        $this->terminal = $terminal;
        $this->history = ProviderStatus::normalizeList($history, $this->value);
        if ([] === $this->history && null !== $this->value) {
            $this->history = [$this->value];
        }
    }

    public static function awaitingFirstStatus(): self
    {
        return new self(null, false);
    }

    public function getValue(): ?string
    {
        return null === $this->value ? null : $this->value->value();
    }

    public function getProviderStatus(): ?ProviderStatus
    {
        return $this->value;
    }

    public function isTerminal(): bool
    {
        return $this->terminal;
    }

    /** @return string[] */
    public function getHistory(): array
    {
        return ProviderStatus::values($this->history);
    }

    /** @return ProviderStatus[] */
    public function getProviderStatusHistory(): array
    {
        return $this->history;
    }
}
