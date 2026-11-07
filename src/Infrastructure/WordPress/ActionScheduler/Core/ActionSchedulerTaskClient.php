<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\ActionScheduler\Core;

interface ActionSchedulerTaskClient
{
    /** @param array<int|string, mixed> $arguments */
    public function hasScheduledAction(string $hook, array $arguments, string $group): bool;

    /** @param array<int|string, mixed> $arguments */
    public function scheduleRecurringAction(
        int $firstRunAt,
        int $interval,
        string $hook,
        array $arguments,
        string $group
    ): void;

    /** @param array<int|string, mixed> $arguments */
    public function scheduleSingleAction(int $runAt, string $hook, array $arguments, string $group): int;

    /** @param array<int|string, mixed> $arguments */
    public function cancelActions(string $hook, array $arguments, string $group): void;

    public function cancelAction(int $actionId): void;

    public function hasScheduledActionId(int $actionId): bool;

    /**
     * @param array<int|string, mixed> $arguments
     * @return int[]
     */
    public function findScheduledActionIds(string $hook, array $arguments, string $group): array;
}
