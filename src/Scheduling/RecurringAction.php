<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Scheduling;

use InvalidArgumentException;

final class RecurringAction
{
    /** @var string */ private $hook;
    /** @var int */ private $interval;
    /** @var array<int|string,mixed> */ private $arguments;
    /** @param array<int|string,mixed> $arguments */ public function __construct(
        string $hook,
        int $interval,
        array $arguments = []
    ) {
        if ('' === $hook || $interval <= 0) {
            throw new InvalidArgumentException('A recurring action needs a hook and positive interval.');
        }
        $this->hook = $hook;
        $this->interval = $interval;
        $this->arguments = $arguments;
    }
    public function getHook(): string
    {
        return $this->hook;
    }

    public function getInterval(): int
    {
        return $this->interval;
    }

    /** @return array<int|string,mixed> */
    public function getArguments(): array
    {
        return $this->arguments;
    }
}
