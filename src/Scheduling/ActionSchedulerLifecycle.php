<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Scheduling;

use RuntimeException;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\ActionScheduler\Core\ActionSchedulerTaskClient;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\ActionScheduler\Core\OneOffActionRecord;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\ActionScheduler\Core\OneOffActionRegistry;

/** Lifecycle reconciliation never runs a worker or makes a domain transition. */
final class ActionSchedulerLifecycle
{
    /** @var ActionSchedulerRegistry */ private $registry;
    /** @var ActionSchedulerTaskClient */ private $client;
    /** @var OneOffActionRegistry */ private $oneOffs;
    /** @var callable */ private $timestamp;
    public function __construct(
        ActionSchedulerRegistry $registry,
        ActionSchedulerTaskClient $client,
        OneOffActionRegistry $oneOffs,
        ?callable $timestamp = null
    ) {
        $this->registry = $registry;
        $this->client = $client;
        $this->oneOffs = $oneOffs;
        $this->timestamp = $timestamp ?: 'time';
    }
    public function reconcile(): ScheduleHealth
    {
        $this->oneOffs->activate();
        $now = (int) call_user_func($this->timestamp);
        foreach ($this->registry->getActions() as $action) {
            if (! $action->isEnabled()) {
                if (
                    $this->client->hasScheduledAction(
                        $action->getHook(),
                        $action->getArguments(),
                        $this->registry->getGroup(),
                    )
                ) {
                    $this->client->cancelActions(
                        $action->getHook(),
                        $action->getArguments(),
                        $this->registry->getGroup(),
                    );
                }
                continue;
            }
            if (
                ! $this->client->hasScheduledAction(
                    $action->getHook(),
                    $action->getArguments(),
                    $this->registry->getGroup(),
                )
            ) {
                $this->client->scheduleRecurringAction(
                    $now,
                    $action->getInterval(),
                    $action->getHook(),
                    $action->getArguments(),
                    $this->registry->getGroup(),
                );
            }
        }
        foreach ($this->oneOffs->all() as $record) {
            if (
                OneOffActionRecord::STATE_CANCEL_REQUESTED === $record->getState()
                || (OneOffActionRecord::STATE_PENDING === $record->getState() && $record->getLeaseUntil() <= $now)
                || (
                    OneOffActionRecord::STATE_SCHEDULED === $record->getState()
                    && ! $this->client->hasScheduledAction(
                        $record->getHook(),
                        $record->getArguments(),
                        $record->getGroup(),
                    )
                )
            ) {
                try {
                    $this->cancelAndProve($record);
                } catch (RuntimeException $e) { /* unresolved tombstone is reported by health and retried later. */
                }
            }
        }
        return $this->health();
    }
    public function health(): ScheduleHealth
    {
        $missing = [];
        $expected = 0;
        foreach ($this->registry->getActions() as $action) {
            if (! $action->isEnabled()) {
                continue;
            }
            ++$expected;
            if (
                ! $this->client->hasScheduledAction(
                    $action->getHook(),
                    $action->getArguments(),
                    $this->registry->getGroup(),
                )
            ) {
                $missing[] = $action->getHook();
            }
        }
        foreach ($this->oneOffs->all() as $record) {
            ++$expected;
            if (
                OneOffActionRecord::STATE_PENDING === $record->getState()
                || OneOffActionRecord::STATE_CANCEL_REQUESTED === $record->getState()
                || ! $this->client->hasScheduledActionId($record->getActionId())
            ) {
                $missing[] = $record->getHook();
            }
        }
        return new ScheduleHealth($this->registry->getGroup(), $expected, $missing);
    }
    public function deactivate(): int
    {
        $this->oneOffs->deactivate(); // Fence first: no enqueuer may pass its post-enqueue check now.
        $cancelled = 0;
        foreach ($this->registry->getActions() as $action) {
            $this->client->cancelActions($action->getHook(), $action->getArguments(), $this->registry->getGroup());
            ++$cancelled;
        }
        foreach ($this->oneOffs->all() as $record) {
            try {
                $this->cancelAndProve($record);
                ++$cancelled;
            } catch (RuntimeException $e) { /* durable tombstone makes unresolved work visible to health/retry. */
            }
        }
        return $cancelled;
    }
    private function cancelAndProve(OneOffActionRecord $record): void
    {
        $tombstone = OneOffActionRecord::STATE_CANCEL_REQUESTED === $record->getState()
            ? $record
            : $this->oneOffs->requestCancellation($record);
        if (null === $tombstone) {
            throw new RuntimeException('Ownership transition lost; record retained.');
        }
        if ($tombstone->getActionId() <= 0) {
            if ($this->client->hasScheduledAction($record->getHook(), $record->getArguments(), $record->getGroup())) {
                throw new RuntimeException('An active action has no recorded exact id; tombstone retained.');
            }
        } else {
            try {
                if ($this->client->hasScheduledActionId($tombstone->getActionId())) {
                    $this->client->cancelAction($tombstone->getActionId());
                }
            } catch (\Throwable $e) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve the previous Throwable; this does not render output.
                throw new RuntimeException('Cancellation uncertain; tombstone retained.', 0, $e);
            }
            if ($this->client->hasScheduledActionId($tombstone->getActionId())) {
                throw new RuntimeException('Cancellation unproven; tombstone retained.');
            }
        }
        if (! $this->oneOffs->delete($tombstone)) {
            throw new RuntimeException('Cancellation cleanup CAS lost; tombstone retained.');
        }
    }
}
