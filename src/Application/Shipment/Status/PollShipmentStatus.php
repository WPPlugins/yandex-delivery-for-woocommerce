<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Shipment\Status;

use DateTimeImmutable;
use Throwable;
use Yandex\Delivery\WooCommerce\Domain\Policy\StatusPolicy;

/**
 * Polls history and shipment info independently. A provider failure is kept as
 * retry state only; it never discards enrichment already persisted by the
 * other provider, nor the previously-confirmed shipment state.
 */
final class PollShipmentStatus
{
    /** @var ShipmentStatusPollingStore */
    private $store;

    /** @var ShipmentHistoryGateway */
    private $history;

    /** @var ShipmentInfoGateway */
    private $info;

    /** @var StatusPolicy */
    private $statusPolicy;

    /** @var OrderStatusApplier */
    private $orders;

    /** @var int */
    private $baseRetryDelaySeconds;

    /** @var int */
    private $regularPollingIntervalSeconds;

    /** @var callable|null Receives the previous and durably saved polling state. */
    private $afterSave;

    public function __construct(
        ShipmentStatusPollingStore $store,
        ShipmentHistoryGateway $history,
        ShipmentInfoGateway $info,
        StatusPolicy $statusPolicy,
        OrderStatusApplier $orders,
        int $regularPollingIntervalSeconds,
        int $baseRetryDelaySeconds = 60,
        ?callable $afterSave = null
    ) {
        if ($regularPollingIntervalSeconds < 0) {
            throw new \InvalidArgumentException('Regular polling interval cannot be negative.');
        }
        $this->store                 = $store;
        $this->history               = $history;
        $this->info                  = $info;
        $this->statusPolicy          = $statusPolicy;
        $this->orders                = $orders;
        $this->baseRetryDelaySeconds = $baseRetryDelaySeconds;
        $this->regularPollingIntervalSeconds = $regularPollingIntervalSeconds;
        $this->afterSave = $afterSave;
    }

    public function execute(ShipmentStatusPollingAttempt $attempt, DateTimeImmutable $now): ShipmentStatusPollingAttempt
    {
        if ($attempt->isTerminal()) {
            return $attempt;
        }

        $updated = $attempt;
        $failed  = false;

        try {
            $updated = $updated->apply($this->history->poll($attempt->getShipmentKey()));
        } catch (Throwable $exception) {
            $failed = true;
        }

        try {
            $updated = $updated->apply($this->info->poll($attempt->getShipmentKey()));
        } catch (Throwable $exception) {
            $failed = true;
        }

        $outcome = $updated->getTerminalOutcome();
        if (null !== $outcome && $outcome !== $attempt->getTerminalOutcome()) {
            $this->orders->apply(
                $updated->getOrderId(),
                $this->statusPolicy->decide($outcome),
            );
        }

        if ($updated->isTerminal()) {
            $updated = $updated->terminal();
        } elseif ($failed) {
            if ($updated->getRetryCount() < $updated->getMaxRetries()) {
                $updated = $updated->retryAt($now, $this->baseRetryDelaySeconds);
            } else {
                $delay = max($this->regularPollingIntervalSeconds, $this->baseRetryDelaySeconds);
                $updated = $updated->scheduleRecoveryPoll($now->modify('+' . $delay . ' seconds'));
            }
        } else {
            $updated = $updated->scheduleNextPoll(
                $now->modify('+' . $this->regularPollingIntervalSeconds . ' seconds'),
            );
        }

        $this->store->save($updated);
        if (null !== $this->afterSave) {
            call_user_func($this->afterSave, $attempt, $updated);
        }

        return $updated;
    }
}
