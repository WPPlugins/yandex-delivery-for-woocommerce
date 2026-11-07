<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\ActionScheduler\Document;

use DateTimeImmutable;
use Yandex\Delivery\WooCommerce\Application\Document\Runtime\DocumentRuntimeQueue;
use Yandex\Delivery\WooCommerce\Domain\Dto\ScheduledTask;
use Yandex\Delivery\WooCommerce\Ports\Scheduler;

/** Maps document work onto the one shared T304 scheduling lifecycle. */
final class ActionSchedulerDocumentJobQueue implements DocumentRuntimeQueue
{
    public const TASK = 'document-job';
    /** @var Scheduler */ private $scheduler;
    /** @var callable */ private $now;
    /** @param callable|null $now Returns DateTimeImmutable. */
    public function __construct(Scheduler $scheduler, ?callable $now = null)
    {
        $this->scheduler = $scheduler;
        $this->now = $now ?: static function (): DateTimeImmutable {
            return new DateTimeImmutable();
        };
    }
    public function enqueue(string $siteId, string $jobId, int $delaySeconds = 0): void
    {
        $runAt = call_user_func($this->now);
        if (!$runAt instanceof DateTimeImmutable) {
            throw new \RuntimeException('Clock is invalid.');
        }
        $this->scheduler->scheduleOnce(
            new ScheduledTask(self::TASK, $siteId, $jobId),
            $runAt->modify('+' . max(0, $delaySeconds) . ' seconds'),
        );
    }
}
