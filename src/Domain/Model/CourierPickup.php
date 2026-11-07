<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Model;

use InvalidArgumentException;
use LogicException;
use Yandex\Delivery\WooCommerce\Domain\Dto\CourierPickup\CreatePickupRequest;

/**
 * Durable, provider-independent record of one merchant pickup instruction.
 *
 * The station identifier is a snapshot, not a foreign key to the mutable
 * warehouse catalogue.  A previously started pickup therefore remains usable
 * when that local warehouse is edited, deactivated, or removed.
 */
final class CourierPickup
{
    /** @var string */
    private $operatorRequestId;
    /** @var string */
    private $stationId;
    /** @var string */
    private $date;
    /** @var string */
    private $interval;
    /** @var string */
    private $volumeM3;
    /** @var int */
    private $weight;
    /** @var bool */
    private $loaders;
    /** @var CourierPickupState */
    private $state;
    /** @var string|null */
    private $providerPickupId;

    public function __construct(
        string $operatorRequestId,
        string $stationId,
        string $date,
        string $interval,
        string $volumeM3,
        int $weight,
        bool $loaders,
        CourierPickupState $state,
        ?string $providerPickupId = null
    ) {
        if ('' === trim($operatorRequestId) || '' === trim($stationId)) {
            throw new InvalidArgumentException('Courier pickup identity and station snapshot are required.');
        }
        if (null !== $providerPickupId && '' === trim($providerPickupId)) {
            throw new InvalidArgumentException('Provider pickup ID cannot be blank.');
        }
        if (
            in_array(
                $state->getValue(),
                [
                    CourierPickupState::ACTIVE, CourierPickupState::CANCEL_SENT, CourierPickupState::COMPLETED,
                ],
                true,
            )
            && null === $providerPickupId
        ) {
            throw new InvalidArgumentException('A provider pickup ID is required for the current state.');
        }

        // Reuse the provider request validation for persisted request snapshots.
        new CreatePickupRequest($stationId, $date, $interval, $volumeM3, $weight, $loaders);
        $this->operatorRequestId = $operatorRequestId;
        $this->stationId         = $stationId;
        $this->date              = $date;
        $this->interval          = $interval;
        $this->volumeM3          = $volumeM3;
        $this->weight            = $weight;
        $this->loaders           = $loaders;
        $this->state             = $state;
        $this->providerPickupId  = $providerPickupId;
    }

    public static function start(string $operatorRequestId, CreatePickupRequest $request): self
    {
        return new self(
            $operatorRequestId,
            $request->getStationId(),
            $request->getDate(),
            $request->getInterval(),
            $request->getVolumeM3(),
            $request->getWeight(),
            $request->hasLoaders(),
            CourierPickupState::fromString(CourierPickupState::NEW),
        );
    }

    public function getOperatorRequestId(): string
    {
        return $this->operatorRequestId;
    }
    public function getStationId(): string
    {
        return $this->stationId;
    }
    public function getState(): CourierPickupState
    {
        return $this->state;
    }
    public function getProviderPickupId(): ?string
    {
        return $this->providerPickupId;
    }
    public function getRequest(): CreatePickupRequest
    {
        return new CreatePickupRequest(
            $this->stationId,
            $this->date,
            $this->interval,
            $this->volumeM3,
            $this->weight,
            $this->loaders,
        );
    }

    /** Persist this state before issuing createPickup(). */
    public function markCallSent(): self
    {
        return $this->transition(CourierPickupState::CALL_SENT);
    }

    public function markCreated(string $providerPickupId): self
    {
        if ('' === trim($providerPickupId)) {
            throw new InvalidArgumentException('Provider pickup ID is required.');
        }
        $this->assertState(CourierPickupState::CALL_SENT);
        return $this->copy(
            CourierPickupState::fromString(CourierPickupState::CALL_SENT)->transitionTo(
                CourierPickupState::fromString(CourierPickupState::ACTIVE),
            ),
            $providerPickupId,
        );
    }

    /** Persist this state before issuing cancelPickup(). */
    public function markCancelSent(): self
    {
        return $this->transition(CourierPickupState::CANCEL_SENT);
    }
    public function markCancelled(): self
    {
        return $this->transition(CourierPickupState::CANCELLED);
    }
    public function markCompleted(): self
    {
        return $this->transition(CourierPickupState::COMPLETED);
    }

    private function transition(string $next): self
    {
        return $this->copy($this->state->transitionTo(CourierPickupState::fromString($next)), $this->providerPickupId);
    }

    private function assertState(string $expected): void
    {
        if ($expected !== $this->state->getValue()) {
            throw new LogicException('Courier pickup is not in the required state.');
        }
    }

    private function copy(CourierPickupState $state, ?string $providerPickupId): self
    {
        return new self(
            $this->operatorRequestId,
            $this->stationId,
            $this->date,
            $this->interval,
            $this->volumeM3,
            $this->weight,
            $this->loaders,
            $state,
            $providerPickupId,
        );
    }
}
