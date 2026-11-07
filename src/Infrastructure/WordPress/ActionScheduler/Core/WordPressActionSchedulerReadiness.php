<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\ActionScheduler\Core;

final class WordPressActionSchedulerReadiness implements ActionSchedulerReadiness
{
    public function isInitialized(): bool
    {
        // @phpstan-ignore-next-line -- Action Scheduler is an optional runtime dependency.
        if (is_callable([ 'ActionScheduler', 'is_initialized' ])) {
            return (bool) call_user_func([ 'ActionScheduler', 'is_initialized' ]);
        }
        // @phpstan-ignore-next-line -- WordPress loading order is runtime-dependent.
        return function_exists('did_action') && did_action('action_scheduler_init') > 0;
    }
}
