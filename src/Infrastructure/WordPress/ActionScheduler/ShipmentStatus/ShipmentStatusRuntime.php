<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\ActionScheduler\ShipmentStatus;

use DateTimeImmutable;
use Throwable;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Email\ShipmentTrackingNotifications;
use Yandex\Delivery\WooCommerce\Application\Shipment\Runtime\ShipmentRuntimeConfiguration;
use Yandex\Delivery\WooCommerce\Application\Shipment\Status\OrderStatusApplier;
use Yandex\Delivery\WooCommerce\Application\Shipment\Status\PollShipmentStatus;
use Yandex\Delivery\WooCommerce\Application\Shipment\Status\RecoverableShipmentStatusPollingStore;
use Yandex\Delivery\WooCommerce\Application\Shipment\Status\ShipmentHistoryGateway;
use Yandex\Delivery\WooCommerce\Application\Shipment\Status\ShipmentInfoGateway;
use Yandex\Delivery\WooCommerce\Application\Shipment\Status\ShipmentStatusPollingAttempt;
use Yandex\Delivery\WooCommerce\Application\Shipment\Status\ShipmentStatusPollingStore;
use Yandex\Delivery\WooCommerce\Domain\Dto\ScheduledTask;
use Yandex\Delivery\WooCommerce\Domain\Policy\StatusDecision;
use Yandex\Delivery\WooCommerce\Domain\Policy\StatusPolicy;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Order\Status\LoopSafeOrderStatusApplier;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Order\Status\WooCommerceOrderStatusGateway;
use Yandex\Delivery\WooCommerce\Ports\Scheduler;
use Yandex\Delivery\WooCommerce\Ports\ErrorLogger;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\ActionScheduler\Core\ActionSchedulingInProgressException;

/**
 * One Action Scheduler identity for first, retry, and regular status polling.
 * The only variable timing comes from the persisted attempt and validated
 * shipment runtime configuration.
 */
final class ShipmentStatusRuntime
{
    public const TASK_NAME = 'shipment-status-poll';

    /** @var ShipmentStatusPollingStore */
    private $store;

    /** @var PollShipmentStatus */
    private $poller;

    /** @var Scheduler */
    private $scheduler;
    /** @var int */
    private $maxRetries;

    /** @var string|null */
    private $recoverySiteId;
    /** @var ErrorLogger|null */
    private $logger;

    private ?ShipmentTrackingNotifications $trackingNotifications;

    public function __construct(
        ShipmentStatusPollingStore $store,
        ShipmentHistoryGateway $history,
        ShipmentInfoGateway $info,
        WooCommerceOrderStatusGateway $orders,
        ShipmentRuntimeConfiguration $configuration,
        Scheduler $scheduler,
        ?string $recoverySiteId = null,
        ?ErrorLogger $logger = null,
        ?ShipmentTrackingNotifications $trackingNotifications = null
    ) {
        $this->store      = $store;
        $this->scheduler  = $scheduler;
        $this->maxRetries = $configuration->maxRetries();
        $this->recoverySiteId = null === $recoverySiteId || '' === trim($recoverySiteId) ? null : $recoverySiteId;
        $this->logger = $logger;
        $this->trackingNotifications = $trackingNotifications;
        $this->poller     = new PollShipmentStatus(
            $store,
            $history,
            $info,
            $this->statusPolicy($configuration),
            $this->orderApplier($orders, $configuration),
            $configuration->regularPollingIntervalSeconds(),
            $configuration->retryBaseDelaySeconds(),
            null === $trackingNotifications ? null : [ $trackingNotifications, 'queue' ],
        );
    }

    public function registerNotifications(): void
    {
        if (null !== $this->trackingNotifications) {
            $this->trackingNotifications->register();
        }
    }

    public function runTrackingNotification(string $shipmentKey, string $siteId): void
    {
        if (null !== $this->trackingNotifications) {
            $this->trackingNotifications->run(ShipmentTrackingNotifications::TASK_NAME, $shipmentKey, $siteId);
        }
    }

    /** Creates the durable polling cursor before scheduling the first poll. */
    public function start(string $siteId, string $shipmentKey, string $orderId, DateTimeImmutable $at): bool
    {
        try {
            $attempt = $this->store->find($shipmentKey);
            if (null === $attempt) {
                $attempt = new ShipmentStatusPollingAttempt($shipmentKey, $orderId, $this->maxRetries);
                $this->store->save($attempt);
            }
            if ($attempt->isTerminal()) {
                return false;
            }

            $this->scheduler->scheduleOnce($this->task($siteId, $shipmentKey), $at);

            return true;
        } catch (Throwable $exception) {
            $this->report('background.shipment_status_start_failed', 'start', $exception);
            return false;
        }
    }

    /** Returns false only when the shipment is terminal or could not be enqueued. */
    public function schedule(string $siteId, string $shipmentKey, DateTimeImmutable $at): bool
    {
        try {
            $attempt = $this->store->find($shipmentKey);
            if (null !== $attempt && $attempt->isTerminal()) {
                return false;
            }
            $this->scheduler->scheduleOnce($this->task($siteId, $shipmentKey), $at);

            return true;
        } catch (Throwable $exception) {
            $this->report('background.shipment_status_schedule_failed', 'schedule', $exception);
            return false;
        }
    }

    public function run(string $siteId, string $shipmentKey, DateTimeImmutable $now): ShipmentStatusRuntimeResult
    {
        try {
            $attempt = $this->store->find($shipmentKey);
            if (null === $attempt) {
                return new ShipmentStatusRuntimeResult(ShipmentStatusRuntimeResult::NOT_FOUND);
            }
            if ($attempt->isTerminal()) {
                return new ShipmentStatusRuntimeResult(ShipmentStatusRuntimeResult::TERMINAL);
            }
            if (! $this->isDue($attempt, $now)) {
                $next = $attempt->needsRetry() ? $attempt->getRetryAt() : $attempt->getNextPollAt();
                if (null !== $next) {
                    $this->scheduler->scheduleOnce($this->task($siteId, $shipmentKey), $next);
                }
                return new ShipmentStatusRuntimeResult(ShipmentStatusRuntimeResult::NOT_DUE);
            }

            $updated = $this->poller->execute($attempt, $now);
            if ($updated->isTerminal()) {
                return new ShipmentStatusRuntimeResult(ShipmentStatusRuntimeResult::TERMINAL);
            }

            $next = $updated->needsRetry() ? $updated->getRetryAt() : $updated->getNextPollAt();
            if (null !== $next) {
                $this->scheduler->scheduleOnce($this->task($siteId, $shipmentKey), $next);
            }

            return new ShipmentStatusRuntimeResult(ShipmentStatusRuntimeResult::UPDATED);
        } catch (ActionSchedulingInProgressException $exception) {
            $this->report('background.shipment_status_scheduling_conflict', 'run', $exception);
            return new ShipmentStatusRuntimeResult(ShipmentStatusRuntimeResult::CONFLICT, 'scheduling_conflict');
        } catch (Throwable $exception) {
            $this->report('background.shipment_status_poll_failed', 'run', $exception);
            return new ShipmentStatusRuntimeResult(ShipmentStatusRuntimeResult::FAILED, 'shipment_status_poll_failed');
        }
    }

    public function poller(): PollShipmentStatus
    {
        return $this->poller;
    }

    /** Ensures that every due durable cursor has one exact scheduled identity. */
    public function recover(DateTimeImmutable $now, int $limit = 100): int
    {
        if (null === $this->recoverySiteId || ! $this->store instanceof RecoverableShipmentStatusPollingStore) {
            return 0;
        }
        $shipmentKeys = $this->store->recoverableShipmentKeys($this->recoverySiteId, $now, $limit);
        foreach ($shipmentKeys as $shipmentKey) {
            $this->scheduler->scheduleOnce($this->task($this->recoverySiteId, $shipmentKey), $now);
        }

        return count($shipmentKeys);
    }

    public function attempt(string $shipmentKey): ?ShipmentStatusPollingAttempt
    {
        return $this->store->find($shipmentKey);
    }

    private function isDue(ShipmentStatusPollingAttempt $attempt, DateTimeImmutable $now): bool
    {
        $retryAt = $attempt->getRetryAt();
        if (null !== $retryAt) {
            return $retryAt <= $now;
        }
        $regularAt = $attempt->getNextPollAt();

        return null === $regularAt || $regularAt <= $now;
    }

    private function task(string $siteId, string $shipmentKey): ScheduledTask
    {
        return new ScheduledTask(self::TASK_NAME, $shipmentKey, $siteId);
    }

    private function orderApplier(
        WooCommerceOrderStatusGateway $orders,
        ShipmentRuntimeConfiguration $configuration
    ): OrderStatusApplier {
        return new LoopSafeOrderStatusApplier($orders, $configuration);
    }

    private function statusPolicy(ShipmentRuntimeConfiguration $configuration): StatusPolicy
    {
        return new StatusPolicy(
            $this->configuredDecision($configuration->deliveredStatus()),
            $this->configuredDecision($configuration->returnedStatus()),
            $this->configuredDecision($configuration->cancelledStatus()),
        );
    }

    private function configuredDecision(string $status): StatusDecision
    {
        return 'no_change' === $status ? StatusDecision::noChange() : StatusDecision::setOrderStatus($status);
    }

    private function report(string $code, string $operation, Throwable $failure): void
    {
        if (null === $this->logger) {
            return;
        }
        try {
            $this->logger->error(
                $code,
                [
                    'component'    => 'background',
                    'operation'    => $operation,
                    'failure_type' => get_class($failure),
                    'failure_file' => basename($failure->getFile()),
                    'failure_line' => $failure->getLine(),
                    'retriable'    => true,
                ],
            );
        } catch (Throwable $loggingFailure) {
        }
    }
}
