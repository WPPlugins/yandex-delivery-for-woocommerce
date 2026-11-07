<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Scheduling;

use InvalidArgumentException;

final class ActionSchedulerRegistry
{
    public const ONE_OFF_HOOK = 'yandex_delivery_woocommerce_task';
    /** @var string */ private $group;
    /** @var RecurringAction[] */ private $actions;
    /** @param RecurringAction[] $actions */ public function __construct(string $group, array $actions)
    {
        if ('' === $group) {
            throw new InvalidArgumentException('An Action Scheduler group is required.');
        }
        $seen = [];
        foreach ($actions as $action) {
            if (! $action instanceof RecurringAction) {
                throw new InvalidArgumentException('Invalid Action Scheduler action.');
            }
            $k = $action->getHook() . ':' . serialize($action->getArguments());
            if (isset($seen[$k])) {
                throw new InvalidArgumentException('Duplicate Action Scheduler action identity.');
            }
            $seen[$k] = true;
        }
        $this->group = $group;
        $this->actions = array_values($actions);
    }
    public function getGroup(): string
    {
        return $this->group;
    }

    /** @return RecurringAction[] */
    public function getActions(): array
    {
        return $this->actions;
    }
}
