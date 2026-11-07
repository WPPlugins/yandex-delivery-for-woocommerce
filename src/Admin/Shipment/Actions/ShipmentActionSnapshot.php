<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Shipment\Actions;

use DateTimeImmutable;
use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Application\Shipment\Cancel\ShipmentCancellationRecord;
use Yandex\Delivery\WooCommerce\Application\Shipment\Status\ShipmentStatusPollingAttempt;
use Yandex\Delivery\WooCommerce\Domain\Model\Shipment;
use Yandex\Delivery\WooCommerce\Domain\Model\ShipmentState;

/** Immutable local evidence consumed by the one shipment action policy. */
final class ShipmentActionSnapshot
{
    /** @var string|null */ private $shipmentState;
    /** @var bool */ private $pollingExists;
    /** @var bool */ private $pollingTerminal;
    /** @var int */ private $retryCount;
    /** @var int */ private $maxRetries;
    /** @var DateTimeImmutable|null */ private $retryAt;
    /** @var string|null */ private $cancellationState;
    /** @var bool */ private $cancellationObserved;

    public function __construct(
        ?string $shipmentState,
        bool $pollingExists,
        bool $pollingTerminal,
        int $retryCount,
        int $maxRetries,
        ?DateTimeImmutable $retryAt,
        ?string $cancellationState,
        bool $cancellationObserved = false
    ) {
        if (null !== $shipmentState) {
            ShipmentState::fromString($shipmentState);
        }
        if (
            0 > $retryCount
            || 0 > $maxRetries
            || (! $pollingExists && ($pollingTerminal || 0 !== $retryCount || 0 !== $maxRetries || null !== $retryAt))
        ) {
            throw new InvalidArgumentException('Shipment action polling snapshot is invalid.');
        }
        if (
            null !== $cancellationState
            && ! in_array(
                $cancellationState,
                [
                    ShipmentCancellationRecord::CLAIMED,
                    ShipmentCancellationRecord::ACCEPTED,
                    ShipmentCancellationRecord::CONFIRMED,
                    ShipmentCancellationRecord::REJECTED,
                    ShipmentCancellationRecord::UNKNOWN,
                ],
                true,
            )
        ) {
            throw new InvalidArgumentException('Shipment action cancellation snapshot is invalid.');
        }

        $this->shipmentState = $shipmentState;
        $this->pollingExists = $pollingExists;
        $this->pollingTerminal = $pollingTerminal;
        $this->retryCount = $retryCount;
        $this->maxRetries = $maxRetries;
        $this->retryAt = $retryAt;
        $this->cancellationState = $cancellationState;
        $this->cancellationObserved = $cancellationObserved;
    }

    public static function fromRuntime(
        ?Shipment $shipment,
        ?ShipmentStatusPollingAttempt $polling,
        ?ShipmentCancellationRecord $cancellation
    ): self {
        return new self(
            null === $shipment ? null : $shipment->getState()->getValue(),
            null !== $polling,
            null !== $polling && $polling->isTerminal(),
            null === $polling ? 0 : $polling->getRetryCount(),
            null === $polling ? 0 : $polling->getMaxRetries(),
            null === $polling ? null : $polling->getRetryAt(),
            null === $cancellation ? null : $cancellation->getState(),
            null !== $polling && $polling->hasObservedCancellation(),
        );
    }

    public function shipmentState(): ?string
    {
        return $this->shipmentState;
    }

    public function pollingExists(): bool
    {
        return $this->pollingExists;
    }

    public function pollingTerminal(): bool
    {
        return $this->pollingTerminal;
    }

    public function retryCount(): int
    {
        return $this->retryCount;
    }

    public function maxRetries(): int
    {
        return $this->maxRetries;
    }

    public function retryAt(): ?DateTimeImmutable
    {
        return $this->retryAt;
    }

    public function cancellationState(): ?string
    {
        return $this->cancellationState;
    }

    public function cancellationObserved(): bool
    {
        return $this->cancellationObserved;
    }
}
