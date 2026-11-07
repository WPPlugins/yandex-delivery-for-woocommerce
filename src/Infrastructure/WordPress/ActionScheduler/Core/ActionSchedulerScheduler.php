<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\ActionScheduler\Core;

use DateTimeImmutable;
use RuntimeException;
use Yandex\Delivery\WooCommerce\Domain\Dto\ScheduledTask;
use Yandex\Delivery\WooCommerce\Ports\Scheduler;
use Yandex\Delivery\WooCommerce\Scheduling\ActionSchedulerRegistry;

final class ActionSchedulerScheduler implements Scheduler
{
    private const LEASE_SECONDS = 60;
    /** @var ActionSchedulerRegistry */ private $registry;
    /** @var ActionSchedulerTaskClient */ private $client;
    /** @var OneOffActionRegistry */ private $oneOffs;
    /** @var callable */ private $now;
    public function __construct(
        ActionSchedulerRegistry $registry,
        ActionSchedulerTaskClient $client,
        OneOffActionRegistry $oneOffs,
        ?callable $now = null
    ) {
        $this->registry = $registry;
        $this->client = $client;
        $this->oneOffs = $oneOffs;
        $this->now = $now ?: 'time';
    }
    public function scheduleOnce(ScheduledTask $task, DateTimeImmutable $runAt): void
    {
        $hook = ActionSchedulerRegistry::ONE_OFF_HOOK;
        $arguments = $this->argumentsFor($task);
        $group = $this->registry->getGroup();
        $generation = $this->oneOffs->getActiveGeneration();
        $now = (int) call_user_func($this->now);
        if (null === $generation) {
            throw new RuntimeException('The site lifecycle is inactive.');
        }
        $claim = $this->oneOffs->claim($hook, $arguments, $group, $generation, $now + self::LEASE_SECONDS);
        if (! $claim->isClaimed()) {
            if (OneOffActionRecord::STATE_SCHEDULED === $claim->getState()) {
                $pendingIds = $this->client->findScheduledActionIds($hook, $arguments, $group);
                if ([ $claim->getActionId() ] === $pendingIds) {
                    return;
                }
                if ([] !== $pendingIds) {
                    throw new ActionSchedulingInProgressException(
                        'The Action Scheduler identity has conflicting pending actions.',
                    );
                }
                // The recorded action is already running or completed. Retire
                // only its CAS-owned identity row, leaving the action itself
                // untouched, so that worker may schedule exactly one successor.
                if (! $this->oneOffs->delete($claim)) {
                    throw new ActionSchedulingInProgressException(
                        'The Action Scheduler predecessor ownership changed.',
                    );
                }
                $claim = $this->oneOffs->claim(
                    $hook,
                    $arguments,
                    $group,
                    $generation,
                    $now + self::LEASE_SECONDS,
                );
                if (! $claim->isClaimed()) {
                    throw new ActionSchedulingInProgressException(
                        'The Action Scheduler successor identity is already owned.',
                    );
                }
            }
            if (
                ! $claim->isClaimed()
                && OneOffActionRecord::STATE_PENDING === $claim->getState()
                && $claim->getLeaseUntil() > $now
            ) {
                throw new ActionSchedulingInProgressException(
                    'The Action Scheduler identity is already being scheduled.',
                );
            }
            if (! $claim->isClaimed()) {
                $this->reconcileRecord($claim);
                throw new ActionSchedulingInProgressException(
                    'The Action Scheduler identity is being reconciled; retry scheduling.',
                );
            }
        }
        if (! $this->oneOffs->isActiveGeneration($generation)) {
            $this->compensate($claim, 0, false);
            throw new RuntimeException('The site lifecycle generation changed before enqueue.');
        }
        $actionId = $this->client->scheduleSingleAction($runAt->getTimestamp(), $hook, $arguments, $group);
        $exists = $this->client->hasScheduledAction($hook, $arguments, $group);
        if ($actionId <= 0) {
            $ids = $this->client->findScheduledActionIds($hook, $arguments, $group);
            if (1 !== count($ids)) {
                throw new RuntimeException(
                    'Action Scheduler did not provide one uniquely resolvable exact action id; claim retained.',
                );
            }
            $actionId = $ids[0];
        }
        // @phpstan-ignore-next-line -- A concurrent lifecycle fence may change the second read.
        if (! $this->oneOffs->isActiveGeneration($generation)) {
            $this->compensate($claim, $actionId, $actionId > 0);
            throw new RuntimeException('The site lifecycle generation changed during enqueue.');
        }
        if ($this->oneOffs->markScheduled($claim, $actionId)) {
            return;
        }
        $current = $this->oneOffs->find($hook, $arguments, $group);
        if (
            null !== $current
            && OneOffActionRecord::STATE_SCHEDULED === $current->getState()
            && $current->getActionId() === $actionId
            && $exists
        ) {
            return;
        }
        $this->compensate($claim, $actionId, $actionId > 0);
        throw new RuntimeException('Action Scheduler ownership was lost while recording the enqueue.');
    }
    public function cancel(ScheduledTask $task): void
    {
        $hook = ActionSchedulerRegistry::ONE_OFF_HOOK;
        $arguments = $this->argumentsFor($task);
        $group = $this->registry->getGroup();
        $record = $this->oneOffs->find($hook, $arguments, $group);
        if (null === $record) {
            return;
        }
        if (OneOffActionRecord::STATE_PENDING === $record->getState()) {
            throw new ActionSchedulingInProgressException(
                'The Action Scheduler identity has a live scheduling claim.',
            );
        }
        $this->reconcileRecord($record);
    }
    private function reconcileRecord(OneOffActionRecord $record): void
    {
        if (
            OneOffActionRecord::STATE_PENDING === $record->getState()
            && $record->getLeaseUntil() > (int) call_user_func($this->now)
        ) {
            throw new ActionSchedulingInProgressException(
                'The Action Scheduler identity has a live scheduling claim.',
            );
        }
        $this->compensate($record, $record->getActionId(), $record->getActionId() > 0);
    }
    /** Cancellation proof is absence of the exact Action Scheduler id. */
    private function compensate(OneOffActionRecord $record, int $actionId, bool $hasExactAction): void
    {
        $tombstone = $this->oneOffs->requestCancellation($record);
        if (null === $tombstone || ($actionId > 0 && 0 === $tombstone->getActionId())) {
            $tombstone = $this->oneOffs->recordCancellationAction($record, $actionId);
        }
        if (null === $tombstone) {
            // A recovered successor owns the identity now. A late enqueuer
            // may cancel only the exact action it created, never that successor.
            if ($hasExactAction && $actionId > 0) {
                $this->cancelExactAction($actionId);
                return;
            }
            throw new RuntimeException('Unable to record cancellation ownership; state retained for reconciliation.');
        }
        if ($hasExactAction && $tombstone->getActionId() > 0) {
            $this->cancelExactAction($tombstone->getActionId());
        } elseif ($this->client->hasScheduledAction($record->getHook(), $record->getArguments(), $record->getGroup())) {
            throw new RuntimeException('An active action has no recorded exact id; tombstone retained.');
        }
        if (! $this->oneOffs->delete($tombstone)) {
            throw new RuntimeException(
                'Cancellation was proven but ownership cleanup lost its CAS; tombstone retained.',
            );
        }
    }
    private function cancelExactAction(int $actionId): void
    {
        try {
            if ($this->client->hasScheduledActionId($actionId)) {
                $this->client->cancelAction($actionId);
            }
        } catch (\Throwable $e) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve the previous Throwable; this does not render output.
            throw new RuntimeException('Action cancellation is uncertain; tombstone retained.', 0, $e);
        }
        if ($this->client->hasScheduledActionId($actionId)) {
            throw new RuntimeException('Action cancellation is not proven; tombstone retained.');
        }
    }
    /** @return array<int,string> */ private function argumentsFor(ScheduledTask $task): array
    {
        return [ $task->getName(), $task->getEntityKey(), $task->getCorrelationId() ];
    }
}
