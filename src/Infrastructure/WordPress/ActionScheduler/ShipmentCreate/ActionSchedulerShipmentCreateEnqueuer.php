<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\ActionScheduler\ShipmentCreate;

use DateTimeImmutable;
use Yandex\Delivery\WooCommerce\Application\Shipment\Runtime\ShipmentRuntimeConfiguration;
use Yandex\Delivery\WooCommerce\Domain\Dto\ScheduledTask;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\ShipmentKey;
use Yandex\Delivery\WooCommerce\Ports\Scheduler;

/**
 * Maps the configured WooCommerce order status to one deduplicated create job.
 */
final class ActionSchedulerShipmentCreateEnqueuer
{
    public const CREATE_TASK  = 'shipment-create-offer';
    public const CONFIRM_TASK = 'shipment-confirm-offer';

    /** @var string */
    private $configuredStatus;

    /** @var Scheduler */
    private $scheduler;

    /** @var callable */
    private $now;

    /** @param callable|null $now Returns the current time. */
    public function __construct(string $configuredStatus, Scheduler $scheduler, ?callable $now = null)
    {
        $this->configuredStatus = self::normalizeStatus($configuredStatus);
        $this->scheduler        = $scheduler;
        $this->now              = null === $now ? static function (): DateTimeImmutable {
            return new DateTimeImmutable();
        } : $now;
    }

    public function isTriggeredBy(string $orderStatus): bool
    {
        return ShipmentRuntimeConfiguration::MANUAL_CREATE !== $this->configuredStatus
            && self::normalizeStatus($orderStatus) === $this->configuredStatus;
    }

    /** Returns true only when the configured status caused an enqueue attempt. */
    public function enqueueForOrderStatus(string $orderStatus, ShipmentKey $shipmentKey, string $correlationId): bool
    {
        if (! $this->isTriggeredBy($orderStatus)) {
            return false;
        }

        $this->scheduler->scheduleOnce(
            new ScheduledTask(self::CREATE_TASK, $shipmentKey->toKey(), $correlationId),
            call_user_func($this->now),
        );

        return true;
    }

    /** Schedules the persisted offer's single confirmation continuation. */
    public function enqueueConfirmation(ShipmentKey $shipmentKey, string $correlationId): void
    {
        $this->scheduler->scheduleOnce(
            new ScheduledTask(self::CONFIRM_TASK, $shipmentKey->toKey(), $correlationId),
            call_user_func($this->now),
        );
    }

    private static function normalizeStatus(string $status): string
    {
        $normalized = preg_replace('/^wc-/', '', trim($status));

        return strtolower(is_string($normalized) ? $normalized : '');
    }
}
