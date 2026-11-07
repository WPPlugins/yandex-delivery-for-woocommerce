<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\ActionScheduler\CourierPickup;

use DateTimeImmutable;
use Yandex\Delivery\WooCommerce\Application\CourierPickup\Lifecycle\CourierPickupContinuationScheduler;
use Yandex\Delivery\WooCommerce\Domain\Dto\ScheduledTask;
use Yandex\Delivery\WooCommerce\Domain\Model\CourierPickup;
use Yandex\Delivery\WooCommerce\Ports\Scheduler;

/** Uses the generic exact-identity Action Scheduler boundary for refreshes. */
final class ActionSchedulerCourierPickupContinuationScheduler implements CourierPickupContinuationScheduler
{
    private const TASK_NAME = 'courier-pickup-refresh';
    /** @var Scheduler */ private $scheduler;

    public function __construct(Scheduler $scheduler)
    {
        $this->scheduler = $scheduler;
    }

    public function scheduleRefresh(CourierPickup $pickup, DateTimeImmutable $runAt): void
    {
        $this->scheduler->scheduleOnce($this->task($pickup), $runAt);
    }

    public function cancelRefresh(CourierPickup $pickup): void
    {
        $this->scheduler->cancel($this->task($pickup));
    }

    private function task(CourierPickup $pickup): ScheduledTask
    {
        // Provider ID is stable after create; use the logical identity before it is available.
        return new ScheduledTask(
            self::TASK_NAME,
            $pickup->getOperatorRequestId(),
            $pickup->getProviderPickupId() ?? $pickup->getOperatorRequestId(),
        );
    }
}
