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
    /** @var ProviderStatus */
    private $value;

    /** @var bool */
    private $terminal;

    /** @var ProviderStatus[] */
    private $history;

    /** @param string[] $history */
    public function __construct(string $value, bool $terminal, array $history = [])
    {
        try {
            $value = ProviderStatus::fromRaw($value);
        } catch (InvalidArgumentException $exception) {
            throw new InvalidArgumentException('Shipment status is required.');
        }

        $this->value    = $value;
        $this->terminal = $terminal;
        $this->history  = [] === $history ? [ $value ] : ProviderStatus::normalizeList($history, $value);
    }

    public function getValue(): string
    {
        return $this->value->value();
    }

    public function getProviderStatus(): ProviderStatus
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
