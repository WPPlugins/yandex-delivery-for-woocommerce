<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\ActionScheduler\Core;

/** Persistent, compare-and-swap ownership registry for exact one-off identities. */
interface OneOffActionRegistry
{
    /** Returns the current active generation, creating the initial active generation when needed. */
    public function activate(): int;
    /** Returns null after a lifecycle fence; scheduling must never reactivate a site. */
    public function getActiveGeneration(): ?int;
    public function isActiveGeneration(int $generation): bool;
    /** Fences enqueuers before any cleanup enumeration and returns the new inactive generation. */
    public function deactivate(): int;
    /** @param array<int|string,mixed> $arguments */
    public function claim(
        string $hook,
        array $arguments,
        string $group,
        int $generation,
        int $leaseUntil
    ): OneOffActionRecord;
    /** @param array<int|string,mixed> $arguments */
    public function find(string $hook, array $arguments, string $group): ?OneOffActionRecord;
    public function markScheduled(OneOffActionRecord $record, int $actionId): bool;
    /** Attaches an action produced before a fencing race to its matching tombstone. */
    public function recordCancellationAction(OneOffActionRecord $record, int $actionId): ?OneOffActionRecord;
    /** Moves this exact row to a durable cancellation tombstone. */
    public function requestCancellation(OneOffActionRecord $record): ?OneOffActionRecord;
    public function delete(OneOffActionRecord $record): bool;
    /** @return OneOffActionRecord[] */
    public function all(): array;
}
