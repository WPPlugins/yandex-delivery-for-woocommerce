<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\CourierPickup\Lifecycle;

use DateInterval;
use DomainException;
use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Domain\Dto\CourierPickup\CourierPickup as ProviderCourierPickup;
use Yandex\Delivery\WooCommerce\Domain\Dto\CourierPickup\CreatePickupRequest;
use Yandex\Delivery\WooCommerce\Domain\Dto\CourierPickup\PickupOption;
use Yandex\Delivery\WooCommerce\Domain\Model\CourierPickup;
use Yandex\Delivery\WooCommerce\Domain\Model\CourierPickupState;
use Yandex\Delivery\WooCommerce\Ports\Clock;
use Yandex\Delivery\WooCommerce\Ports\CourierPickupApi;
use Yandex\Delivery\WooCommerce\Ports\CourierPickupRepository;

/**
 * Coordinates provider calls around durable state changes.
 *
 * A CALL_SENT or CANCEL_SENT record is deliberately never replayed: the
 * current courier contract provides no idempotency key or lookup by our
 * operator identity, so a retry could create another logical pickup.
 */
final class CourierPickupLifecycle
{
    /** @var CourierPickupRepository */ private $repository;
    /** @var CourierPickupApi */ private $api;
    /** @var Clock */ private $clock;
    /** @var DateInterval */ private $refreshDelay;
    /** @var CourierPickupContinuationScheduler|null */ private $scheduler;

    public function __construct(
        CourierPickupRepository $repository,
        CourierPickupApi $api,
        Clock $clock,
        DateInterval $refreshDelay,
        ?CourierPickupContinuationScheduler $scheduler = null
    ) {
        $this->repository   = $repository;
        $this->api          = $api;
        $this->clock        = $clock;
        $this->refreshDelay = $refreshDelay;
        $this->scheduler    = $scheduler;
    }

    /** @return PickupOption[] */
    public function getPickupOptions(string $stationId): array
    {
        if ('' === trim($stationId)) {
            throw new InvalidArgumentException('Station ID is required.');
        }

        return $this->api->getPickupOptions($stationId);
    }

    public function latestForStation(string $stationId): ?CourierPickup
    {
        if ('' === trim($stationId)) {
            throw new InvalidArgumentException('Station ID is required.');
        }

        return $this->repository->findLatestForStation($stationId);
    }

    public function find(string $operatorRequestId): ?CourierPickup
    {
        if ('' === trim($operatorRequestId)) {
            throw new InvalidArgumentException('Operator request ID is required.');
        }

        return $this->repository->find($operatorRequestId);
    }

    public function call(string $operatorRequestId, CreatePickupRequest $request): CourierPickup
    {
        if ('' === trim($operatorRequestId)) {
            throw new InvalidArgumentException('Operator request ID is required.');
        }
        $pickup = $this->repository->reserve(CourierPickup::start($operatorRequestId, $request));
        if (CourierPickupState::NEW !== $pickup->getState()->getValue()) {
            $this->continueOrStop($pickup);
            return $pickup;
        }

        $this->assertPickupOptionIsStillAvailable($pickup->getRequest());

        $claimed = $pickup->markCallSent();
        if (! $this->repository->saveIfState($claimed, $pickup->getState())) {
            $pickup = $this->required($operatorRequestId);
            $this->continueOrStop($pickup);
            return $pickup;
        }
        $pickup  = $claimed;
        $created = $this->api->createPickup($pickup->getRequest());
        $active  = $pickup->markCreated($created->getPickupId());
        $pickup  = $this->repository->saveIfState($active, $pickup->getState())
            ? $active
            : $this->required($operatorRequestId);
        $this->continueOrStop($pickup);

        return $pickup;
    }

    public function refresh(string $operatorRequestId): CourierPickup
    {
        $pickup = $this->required($operatorRequestId);
        if ($pickup->getState()->isTerminal() || CourierPickupState::CALL_SENT === $pickup->getState()->getValue()) {
            $this->continueOrStop($pickup);
            return $pickup;
        }
        $providerPickupId = $pickup->getProviderPickupId();
        if (null === $providerPickupId) {
            throw new DomainException('A refreshable courier pickup requires a provider pickup ID.');
        }

        $scheduled = $this->api->listScheduledPickups($pickup->getStationId());
        $providerPickup = $scheduled[ $providerPickupId ] ?? $this->api->retrievePickup($providerPickupId);
        $status = $providerPickup->getStatus();
        $before = $pickup;
        if (ProviderCourierPickup::STATUS_COMPLETED === $status) {
            $pickup = $pickup->markCompleted();
        } elseif (ProviderCourierPickup::STATUS_CANCELLED === $status) {
            $pickup = $pickup->markCancelled();
        } elseif (ProviderCourierPickup::STATUS_SCHEDULED !== $status) {
            throw new DomainException('Courier pickup provider status is invalid.');
        }

        if ($pickup !== $before && ! $this->repository->saveIfState($pickup, $before->getState())) {
            $pickup = $this->required($operatorRequestId);
        } elseif ($pickup === $before) {
            // A status read is side-effect free. Reload instead of writing the stale
            // ACTIVE snapshot over a concurrent cancellation claim.
            $pickup = $this->required($operatorRequestId);
        }
        $this->continueOrStop($pickup);

        return $pickup;
    }

    public function cancel(string $operatorRequestId): CourierPickup
    {
        $pickup = $this->required($operatorRequestId);
        if ($pickup->getState()->isTerminal() || CourierPickupState::CANCEL_SENT === $pickup->getState()->getValue()) {
            $this->continueOrStop($pickup);
            return $pickup;
        }
        if (CourierPickupState::CALL_SENT === $pickup->getState()->getValue()) {
            throw new DomainException('Cannot cancel a courier pickup with an indeterminate create outcome.');
        }
        if (CourierPickupState::NEW === $pickup->getState()->getValue()) {
            $cancelled = $pickup->markCancelled();
            $pickup    = $this->repository->saveIfState(
                $cancelled,
                $pickup->getState(),
            ) ? $cancelled : $this->required($operatorRequestId);
            $this->continueOrStop($pickup);
            return $pickup;
        }

        $providerPickupId = $pickup->getProviderPickupId();
        if (null === $providerPickupId) {
            throw new DomainException('An active courier pickup requires a provider pickup ID.');
        }
        $claimed = $pickup->markCancelSent();
        if (! $this->repository->saveIfState($claimed, $pickup->getState())) {
            $pickup = $this->required($operatorRequestId);
            $this->continueOrStop($pickup);
            return $pickup;
        }
        $pickup = $claimed;
        $this->scheduleIfRefreshable($pickup);
        $this->api->cancelPickup($providerPickupId);
        $cancelled = $pickup->markCancelled();
        $pickup    = $this->repository->saveIfState(
            $cancelled,
            $pickup->getState(),
        ) ? $cancelled : $this->required($operatorRequestId);
        $this->continueOrStop($pickup);

        return $pickup;
    }

    private function required(string $operatorRequestId): CourierPickup
    {
        $pickup = $this->repository->find($operatorRequestId);
        if (null === $pickup) {
            throw new DomainException('Courier pickup was not found.');
        }
        return $pickup;
    }

    private function assertPickupOptionIsStillAvailable(CreatePickupRequest $request): void
    {
        foreach ($this->api->getPickupOptions($request->getStationId()) as $option) {
            if ($request->getDate() === $option->getDate() && $request->getInterval() === $option->getInterval()) {
                return;
            }
        }

        throw new CourierPickupSlotUnavailable('Selected courier pickup slot is no longer available.');
    }

    private function scheduleIfRefreshable(CourierPickup $pickup): void
    {
        if (
            null !== $this->scheduler
            && in_array(
                $pickup->getState()->getValue(),
                [ CourierPickupState::ACTIVE, CourierPickupState::CANCEL_SENT ],
                true,
            )
        ) {
            $this->scheduler->scheduleRefresh($pickup, $this->clock->now()->add($this->refreshDelay));
        }
    }

    private function cancelRefresh(CourierPickup $pickup): void
    {
        if (null !== $this->scheduler) {
            $this->scheduler->cancelRefresh($pickup);
        }
    }

    private function continueOrStop(CourierPickup $pickup): void
    {
        if ($pickup->getState()->isTerminal()) {
            $this->cancelRefresh($pickup);
            return;
        }
        $this->scheduleIfRefreshable($pickup);
    }
}
