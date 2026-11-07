<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\CourierPickup\Lifecycle;

use DateTimeImmutable;
use Yandex\Delivery\WooCommerce\Domain\Model\CourierPickup;

interface CourierPickupContinuationScheduler
{
    public function scheduleRefresh(CourierPickup $pickup, DateTimeImmutable $runAt): void;
    public function cancelRefresh(CourierPickup $pickup): void;
}
