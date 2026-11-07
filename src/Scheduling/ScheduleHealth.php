<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Scheduling;

final class ScheduleHealth
{
    /** @var string */ private $group;
    /** @var int */ private $expectedCount;
    /** @var string[] */ private $missingHooks;
    /** @param string[] $missingHooks */ public function __construct(
        string $group,
        int $expectedCount,
        array $missingHooks
    ) {
        $this->group = $group;
        $this->expectedCount = $expectedCount;
        $this->missingHooks = array_values($missingHooks);
    }
    public function isHealthy(): bool
    {
        return [] === $this->missingHooks;
    }

    public function getGroup(): string
    {
        return $this->group;
    }

    public function getExpectedCount(): int
    {
        return $this->expectedCount;
    }

    public function getRegisteredCount(): int
    {
        return $this->expectedCount - count($this->missingHooks);
    }

    /** @return string[] */
    public function getMissingHooks(): array
    {
        return $this->missingHooks;
    }
}
