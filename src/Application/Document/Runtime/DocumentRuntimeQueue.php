<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Document\Runtime;

/** Site-scoped queue boundary for durable document jobs. */
interface DocumentRuntimeQueue
{
    public function enqueue(string $siteId, string $jobId, int $delaySeconds): void;
}
