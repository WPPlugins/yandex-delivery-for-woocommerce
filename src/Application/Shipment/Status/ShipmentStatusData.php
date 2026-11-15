<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Shipment\Status;

use Yandex\Delivery\WooCommerce\Domain\ValueObject\ProviderStatus;

/**
 * The independently-observed part of a shipment status response.
 *
 * An observed cancellation can precede a return, so an outcome does not
 * necessarily mean that polling should stop.
 */
final class ShipmentStatusData
{
    /** @var string|null */
    private $trackingNumber;

    private ?string $trackingUrl;

    /** @var string|null */
    private $terminalOutcome;

    /** @var bool */
    private $terminal;

    /** @var ProviderStatus[] */
    private $providerStatusHistory;

    /** @param array<int, ProviderStatus|string> $providerStatusHistory */
    public function __construct(
        ?string $trackingNumber,
        ?string $terminalOutcome,
        ?bool $terminal = null,
        array $providerStatusHistory = [],
        ?string $trackingUrl = null
    ) {
        $this->trackingNumber        = $trackingNumber;
        $this->trackingUrl           = $trackingUrl;
        $this->terminalOutcome       = $terminalOutcome;
        $this->terminal              = $terminal ?? (null !== $terminalOutcome && '' !== $terminalOutcome);
        $this->providerStatusHistory = ProviderStatus::normalizeList($providerStatusHistory);
    }

    public function getTrackingNumber(): ?string
    {
        return $this->trackingNumber;
    }

    public function getTrackingUrl(): ?string
    {
        return $this->trackingUrl;
    }

    public function getTerminalOutcome(): ?string
    {
        return $this->terminalOutcome;
    }

    public function isTerminal(): bool
    {
        return $this->terminal;
    }

    /** @return string[] */
    public function getProviderStatusHistory(): array
    {
        return ProviderStatus::values($this->providerStatusHistory);
    }

    /** @return ProviderStatus[] */
    public function getTypedProviderStatusHistory(): array
    {
        return $this->providerStatusHistory;
    }
}
