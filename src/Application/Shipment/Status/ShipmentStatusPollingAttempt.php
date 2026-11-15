<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Shipment\Status;

use DateTimeImmutable;
use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Domain\Policy\StatusPolicy;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\ProviderStatus;

/**
 * Persisted polling state. It intentionally holds enrichment separately from
 * the confirmed shipment: polling may add information but never replaces the
 * previously-confirmed shipment state.
 */
final class ShipmentStatusPollingAttempt
{
    /** @var string */
    private $shipmentKey;

    /** @var string */
    private $orderId;

    /** @var string|null */
    private $trackingNumber;

    private ?string $trackingUrl;

    /** @var string|null */
    private $terminalOutcome;

    /** @var bool */
    private $terminal;

    /** @var int */
    private $retryCount;

    /** @var int */
    private $maxRetries;

    /** @var DateTimeImmutable|null */
    private $retryAt;

    /** @var DateTimeImmutable|null */
    private $nextPollAt;

    /** @var int */
    private $rowVersion;

    /** @var ProviderStatus[] */
    private $providerStatusHistory;

    /** @param array<int, ProviderStatus|string> $providerStatusHistory */
    public function __construct(
        string $shipmentKey,
        string $orderId,
        int $maxRetries,
        ?string $trackingNumber = null,
        ?string $terminalOutcome = null,
        bool $terminal = false,
        int $retryCount = 0,
        ?DateTimeImmutable $retryAt = null,
        ?DateTimeImmutable $nextPollAt = null,
        int $rowVersion = 1,
        array $providerStatusHistory = [],
        ?string $trackingUrl = null
    ) {
        if ($maxRetries < 0 || $retryCount < 0 || $rowVersion < 1) {
            throw new InvalidArgumentException('Retry counts cannot be negative.');
        }

        // Before tracking details were separated, this field contained sharing_url.
        if (null !== $trackingNumber && 1 === preg_match('~^https?://~i', $trackingNumber)) {
            $trackingUrl = $trackingUrl ?? $trackingNumber;
            $trackingNumber = null;
        }
        $this->trackingUrl = $trackingUrl;
        $this->shipmentKey          = $shipmentKey;
        $this->orderId              = $orderId;
        $this->maxRetries           = $maxRetries;
        $this->trackingNumber       = $trackingNumber;
        $this->terminalOutcome      = $terminalOutcome;
        $this->terminal             = $terminal;
        $this->retryCount           = $retryCount;
        $this->retryAt              = $retryAt;
        $this->nextPollAt           = $nextPollAt;
        $this->rowVersion           = $rowVersion;
        $this->providerStatusHistory = ProviderStatus::mergeLists([], $providerStatusHistory);
    }

    public function getShipmentKey(): string
    {
        return $this->shipmentKey;
    }

    public function getOrderId(): string
    {
        return $this->orderId;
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

    public function hasObservedCancellation(): bool
    {
        if ($this->terminal && StatusPolicy::CANCELLED === $this->terminalOutcome) {
            return true;
        }

        foreach ($this->getProviderStatusHistory() as $status) {
            if (in_array(strtolower($status), ['cancelled', 'canceled'], true)) {
                return true;
            }
        }

        return false;
    }

    public function getRetryCount(): int
    {
        return $this->retryCount;
    }

    public function getMaxRetries(): int
    {
        return $this->maxRetries;
    }

    public function getRowVersion(): int
    {
        return $this->rowVersion;
    }

    public function getRetryAt(): ?DateTimeImmutable
    {
        return $this->retryAt;
    }

    public function getNextPollAt(): ?DateTimeImmutable
    {
        return $this->nextPollAt;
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

    public function needsRetry(): bool
    {
        return ! $this->terminal && null !== $this->retryAt && $this->retryCount <= $this->maxRetries;
    }

    public function needsRegularPoll(): bool
    {
        return ! $this->terminal && null !== $this->nextPollAt;
    }

    public function apply(ShipmentStatusData $data): self
    {
        $tracking = $data->getTrackingNumber();
        $url = $data->getTrackingUrl();
        $outcome  = $data->getTerminalOutcome();

        return new self(
            $this->shipmentKey,
            $this->orderId,
            $this->maxRetries,
            null === $tracking || '' === $tracking ? $this->trackingNumber : $tracking,
            null === $outcome || '' === $outcome ? $this->terminalOutcome : $outcome,
            $this->terminal || $data->isTerminal(),
            $this->retryCount,
            $this->retryAt,
            $this->nextPollAt,
            $this->rowVersion,
            ProviderStatus::mergeLists($this->providerStatusHistory, $data->getTypedProviderStatusHistory()),
            null === $url || '' === $url ? $this->trackingUrl : $url,
        );
    }

    public function retryAt(DateTimeImmutable $time, int $baseDelaySeconds): self
    {
        if ($baseDelaySeconds < 1) {
            throw new InvalidArgumentException('The retry delay must be positive.');
        }

        $nextRetry = $this->retryCount + 1;
        $delay     = $baseDelaySeconds * (2 ** ($nextRetry - 1));
        $retryAt   = $time->modify('+' . $delay . ' seconds');
        if (false === $retryAt) {
            throw new InvalidArgumentException('The retry delay is invalid.');
        }

        return new self(
            $this->shipmentKey,
            $this->orderId,
            $this->maxRetries,
            $this->trackingNumber,
            $this->terminalOutcome,
            $this->terminal,
            $nextRetry,
            $nextRetry > $this->maxRetries ? null : $retryAt,
            null,
            $this->rowVersion,
            $this->providerStatusHistory,
            $this->trackingUrl,
        );
    }

    public function scheduleNextPoll(DateTimeImmutable $at): self
    {
        return new self(
            $this->shipmentKey,
            $this->orderId,
            $this->maxRetries,
            $this->trackingNumber,
            $this->terminalOutcome,
            $this->terminal,
            0,
            null,
            $at,
            $this->rowVersion,
            $this->providerStatusHistory,
            $this->trackingUrl,
        );
    }

    /** Keep checking after fast retries are exhausted, without growing the retry counter. */
    public function scheduleRecoveryPoll(DateTimeImmutable $at): self
    {
        return new self(
            $this->shipmentKey,
            $this->orderId,
            $this->maxRetries,
            $this->trackingNumber,
            $this->terminalOutcome,
            $this->terminal,
            $this->maxRetries + 1,
            null,
            $at,
            $this->rowVersion,
            $this->providerStatusHistory,
            $this->trackingUrl,
        );
    }

    public function terminal(): self
    {
        return new self(
            $this->shipmentKey,
            $this->orderId,
            $this->maxRetries,
            $this->trackingNumber,
            $this->terminalOutcome,
            true,
            0,
            null,
            null,
            $this->rowVersion,
            $this->providerStatusHistory,
            $this->trackingUrl,
        );
    }
}
