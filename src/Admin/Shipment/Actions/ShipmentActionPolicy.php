<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Shipment\Actions;

use DateTimeImmutable;
use Yandex\Delivery\WooCommerce\Application\Shipment\Cancel\ShipmentCancellationRecord;
use Yandex\Delivery\WooCommerce\Domain\Model\ShipmentState;

/** The single local state/action matrix shared by row projection and mutations. */
final class ShipmentActionPolicy
{
    public function decide(ShipmentActionSnapshot $snapshot, DateTimeImmutable $now): ShipmentActionAvailability
    {
        $cancellation = $snapshot->cancellationState();
        if ($snapshot->cancellationObserved() || ShipmentCancellationRecord::CONFIRMED === $cancellation) {
            $active = $snapshot->pollingExists() && ! $snapshot->pollingTerminal();

            return new ShipmentActionAvailability(
                false,
                $active && $this->retryIsDue($snapshot, $now),
                false,
                false,
                $active,
            );
        }
        if (
            ShipmentCancellationRecord::CLAIMED === $cancellation
            || ShipmentCancellationRecord::UNKNOWN === $cancellation
        ) {
            return new ShipmentActionAvailability(
                false,
                false,
                false,
                true,
                $snapshot->pollingExists() && ! $snapshot->pollingTerminal(),
            );
        }
        if (ShipmentCancellationRecord::REJECTED === $cancellation) {
            return new ShipmentActionAvailability(false, false, false);
        }

        $retry = $this->retryIsDue($snapshot, $now);
        if (ShipmentCancellationRecord::ACCEPTED === $cancellation) {
            if (! $snapshot->pollingExists() || $snapshot->pollingTerminal()) {
                return new ShipmentActionAvailability(false, false, false);
            }

            return new ShipmentActionAvailability(false, $retry, false, false, true);
        }

        $state = $snapshot->shipmentState();
        if (
            ShipmentState::MANUAL_ACTION_REQUIRED === $state
            || ShipmentState::CREATE_SENT === $state
            || ShipmentState::CONFIRM_SENT === $state
        ) {
            return new ShipmentActionAvailability(false, false, false, true);
        }

        if (! $snapshot->pollingExists()) {
            if (null === $state || ShipmentState::NEW === $state || ShipmentState::OFFER_RECEIVED === $state) {
                return new ShipmentActionAvailability(true, false, false);
            }

            return new ShipmentActionAvailability(false, false, ShipmentState::CONFIRMED === $state);
        }
        if ($snapshot->pollingTerminal()) {
            return new ShipmentActionAvailability(false, false, false);
        }

        return new ShipmentActionAvailability(
            false,
            $retry,
            null === $state || ShipmentState::CONFIRMED === $state,
            false,
            true,
        );
    }

    private function retryIsDue(ShipmentActionSnapshot $snapshot, DateTimeImmutable $now): bool
    {
        return null !== $snapshot->retryAt()
            && $snapshot->retryCount() <= $snapshot->maxRetries()
            && $snapshot->retryAt() <= $now;
    }
}
