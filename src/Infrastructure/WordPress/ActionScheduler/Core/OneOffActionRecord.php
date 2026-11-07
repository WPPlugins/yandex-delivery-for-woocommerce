<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\ActionScheduler\Core;

final class OneOffActionRecord
{
    public const STATE_PENDING = 'pending';
    public const STATE_SCHEDULED = 'scheduled';
    public const STATE_CANCEL_REQUESTED = 'cancel_requested';

    /** @var string */ private $key;
    /** @var string */ private $rawValue;
    /** @var string */ private $hook;
    /** @var array<int|string,mixed> */ private $arguments;
    /** @var string */ private $group;
    /** @var string */ private $state;
    /** @var string */ private $owner;
    /** @var int */ private $generation;
    /** @var int */ private $leaseUntil;
    /** @var int */ private $actionId;
    /** @var bool */ private $claimed;

    /** @param array<int|string,mixed> $arguments */
    public function __construct(
        string $key,
        string $rawValue,
        string $hook,
        array $arguments,
        string $group,
        string $state,
        string $owner,
        int $generation,
        int $leaseUntil,
        int $actionId,
        bool $claimed
    ) {
        $this->key = $key;
        $this->rawValue = $rawValue;
        $this->hook = $hook;
        $this->arguments = $arguments;
        $this->group = $group;
        $this->state = $state;
        $this->owner = $owner;
        $this->generation = $generation;
        $this->leaseUntil = $leaseUntil;
        $this->actionId = $actionId;
        $this->claimed = $claimed;
    }
    public function getKey(): string
    {
        return $this->key;
    }
    public function getRawValue(): string
    {
        return $this->rawValue;
    }
    public function getHook(): string
    {
        return $this->hook;
    }
    /** @return array<int|string,mixed> */ public function getArguments(): array
    {
        return $this->arguments;
    }
    public function getGroup(): string
    {
        return $this->group;
    }
    public function getState(): string
    {
        return $this->state;
    }
    public function getOwner(): string
    {
        return $this->owner;
    }
    public function getGeneration(): int
    {
        return $this->generation;
    }
    public function getLeaseUntil(): int
    {
        return $this->leaseUntil;
    }
    public function getActionId(): int
    {
        return $this->actionId;
    }
    public function isClaimed(): bool
    {
        return $this->claimed;
    }
}
