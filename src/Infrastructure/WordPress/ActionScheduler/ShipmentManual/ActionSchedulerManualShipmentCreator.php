<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\ActionScheduler\ShipmentManual;

use DateTimeImmutable;
use RuntimeException;
use Yandex\Delivery\WooCommerce\Admin\Shipment\Actions\ManualShipmentCreator;
use Yandex\Delivery\WooCommerce\Application\Shipment\Create\ShipmentCreateInputLoader;
use Yandex\Delivery\WooCommerce\Domain\Dto\ScheduledTask;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\ActionScheduler\ShipmentCreate\{
    ActionSchedulerShipmentCreateEnqueuer,
};
use Yandex\Delivery\WooCommerce\Ports\Scheduler;

/**
 * Manual create is only a durable-handoff validation plus the already shared
 * T304 one-off identity. It has no provider client and no scheduling facade.
 */
final class ActionSchedulerManualShipmentCreator implements ManualShipmentCreator
{
    /** @var ShipmentCreateInputLoader */ private $inputs;
    /** @var Scheduler */ private $scheduler;
    /** @var callable */ private $identity;
    /** @var callable */ private $now;
    /** @var callable|null */ private $prepare;

    /**
     * @param callable      $identity Receives shipment key and returns persisted operator request id.
     * @param callable|null $prepare  Materializes the frozen checkout handoff before identity lookup.
     */
    public function __construct(
        ShipmentCreateInputLoader $inputs,
        Scheduler $scheduler,
        callable $identity,
        ?callable $now = null,
        ?callable $prepare = null
    ) {
        $this->inputs = $inputs;
        $this->scheduler = $scheduler;
        $this->identity = $identity;
        $this->now = $now ?: static function (): DateTimeImmutable {
            return new DateTimeImmutable('now');
        };
        $this->prepare = $prepare;
    }

    public function create(string $shipmentKey): void
    {
        if (null !== $this->prepare) {
            call_user_func($this->prepare, $shipmentKey);
        }
        $correlation = (string) call_user_func($this->identity, $shipmentKey);
        if ('' === trim($correlation)) {
            throw new RuntimeException('Durable shipment identity is unavailable.');
        }
        $request = $this->inputs->load($shipmentKey, $correlation);
        if ($request->getShipmentKey()->toKey() !== $shipmentKey || $request->getOperatorRequestId() !== $correlation) {
            throw new RuntimeException('Durable shipment input identity does not match.');
        }
        $now = call_user_func($this->now);
        if (! $now instanceof DateTimeImmutable) {
            throw new RuntimeException('Clock is invalid.');
        }
        $this->scheduler->scheduleOnce(
            new ScheduledTask(ActionSchedulerShipmentCreateEnqueuer::CREATE_TASK, $shipmentKey, $correlation),
            $now,
        );
    }
}
