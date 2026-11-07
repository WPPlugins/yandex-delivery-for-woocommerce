<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Ports;

use DateTimeImmutable;
use Yandex\Delivery\WooCommerce\Domain\Dto\ScheduledTask;

/**
 * Adapter-neutral asynchronous scheduling contract.
 */
interface Scheduler
{
    public function scheduleOnce(ScheduledTask $task, DateTimeImmutable $runAt): void;

    public function cancel(ScheduledTask $task): void;
}
