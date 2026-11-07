<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\ActionScheduler\Core;

interface ActionSchedulerReadiness
{
    public function isInitialized(): bool;
}
