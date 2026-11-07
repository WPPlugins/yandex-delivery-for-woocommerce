<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Module\Runtime;

use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\ActionScheduler\Core\ActionSchedulerReadiness;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\ActionScheduler\Core\WordPressActionSchedulerReadiness;
use Yandex\Delivery\WooCommerce\Scheduling\ActionSchedulerLifecycle;
use Yandex\Delivery\WooCommerce\Scheduling\ScheduleHealth;

final class ActionSchedulerRuntime
{
    /** @var ActionSchedulerLifecycle */ private $lifecycle;
    /** @var ActionSchedulerReadiness */ private $readiness;
    /** @var string|null */ private $deferred;
    /** @var bool */ private $registered = false;
    public function __construct(ActionSchedulerLifecycle $lifecycle, ?ActionSchedulerReadiness $readiness = null)
    {
        $this->lifecycle = $lifecycle;
        $this->readiness = $readiness ?: new WordPressActionSchedulerReadiness();
    }
    public function activate(): ?ScheduleHealth
    {
        return $this->reconcileWhenReady();
    }

    public function upgrade(): ?ScheduleHealth
    {
        return $this->reconcileWhenReady();
    }

    public function health(): ?ScheduleHealth
    {
        return $this->readiness->isInitialized() ? $this->lifecycle->health() : null;
    }
    public function deactivate(): int
    {
        if ($this->readiness->isInitialized()) {
            return $this->lifecycle->deactivate();
        }
        $this->deferred = 'deactivate';
        $this->defer();
        return 0;
    }
    public function reconcileAfterInitialization(): void
    {
        $op = $this->deferred ?: 'reconcile';
        $this->deferred = null;
        $this->registered = false;
        if ('deactivate' === $op) {
            $this->lifecycle->deactivate();
            return;
        }
        $this->lifecycle->reconcile();
    }
    private function reconcileWhenReady(): ?ScheduleHealth
    {
        if ($this->readiness->isInitialized()) {
            return $this->lifecycle->reconcile();
        }
        if (null === $this->deferred) {
            $this->deferred = 'reconcile';
        } $this->defer();
        return null;
    }
    private function defer(): void
    {
        if ($this->registered) {
            return;
        }
        add_action('action_scheduler_init', [ $this, 'reconcileAfterInitialization' ], 1, 0);
        $this->registered = true;
    }
}
