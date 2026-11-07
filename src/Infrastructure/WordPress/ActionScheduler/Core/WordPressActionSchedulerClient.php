<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\ActionScheduler\Core;

use RuntimeException;

final class WordPressActionSchedulerClient implements ActionSchedulerTaskClient
{
    public function hasScheduledAction(string $hook, array $arguments, string $group): bool
    {
        if (function_exists('as_has_scheduled_action')) {
            return false !== as_has_scheduled_action($hook, $arguments, $group);
        } $this->assertAvailable('as_next_scheduled_action');
        return false !== as_next_scheduled_action($hook, $arguments, $group);
    }
    public function scheduleRecurringAction(
        int $firstRunAt,
        int $interval,
        string $hook,
        array $arguments,
        string $group
    ): void {
        $this->assertAvailable('as_schedule_recurring_action');
        as_schedule_recurring_action($firstRunAt, $interval, $hook, $arguments, $group, true);
    }
    public function scheduleSingleAction(int $runAt, string $hook, array $arguments, string $group): int
    {
        $this->assertAvailable('as_schedule_single_action');
        // The CAS registry prevents duplicate successors. AS uniqueness also
        // rejects the still-running predecessor, blocking its next poll.
        return (int) as_schedule_single_action($runAt, $hook, $arguments, $group, false);
    }
    public function cancelActions(string $hook, array $arguments, string $group): void
    {
        $this->assertAvailable('as_unschedule_all_actions');
        as_unschedule_all_actions($hook, $arguments, $group);
    }
    public function cancelAction(int $actionId): void
    {
        $store = $this->store();
        $store->cancel_action($actionId);
    }
    public function hasScheduledActionId(int $actionId): bool
    {
        if ($actionId <= 0) {
            return false;
        }
        $store = $this->store();
        if (! is_callable([ $store, 'get_status' ])) {
            throw new RuntimeException('Action Scheduler action status API is not available.');
        }
        try {
            $status = $store->get_status($actionId);
        } catch (\Throwable $exception) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve the previous Throwable; this does not render output.
            throw new RuntimeException('Action Scheduler action status is unavailable.', 0, $exception);
        }

        return in_array($status, [ 'pending', 'in-progress' ], true);
    }
    public function findScheduledActionIds(string $hook, array $arguments, string $group): array
    {
        $ids = $this->store()->query_actions(
            [ 'hook' => $hook, 'args' => $arguments, 'group' => $group, 'status' => 'pending' ],
        );
        $ids = is_array($ids) ? $ids : [];
        return array_values(array_filter(array_map('intval', $ids), static function (int $id): bool {
            return $id > 0;
        }));
    }
    /** Action Scheduler's store API is the supported exact action-id boundary. */
    private function store(): \ActionScheduler_Store
    {
        // @phpstan-ignore-next-line -- Action Scheduler is an optional runtime dependency.
        if (! is_callable([ 'ActionScheduler', 'store' ])) {
            throw new RuntimeException('Action Scheduler is not available.');
        } return \ActionScheduler::store();
    }
    private function assertAvailable(string $function): void
    {
        if (! function_exists($function)) {
            throw new RuntimeException('Action Scheduler is not available.');
        }
    }
}
