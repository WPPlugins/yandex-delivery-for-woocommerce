<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\CourierPickup\ReadModel;

use DateTimeImmutable;
use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Domain\Model\CourierPickupState;

/** Bounded local pickup detail over the frozen composition and local timeline. */
final class CourierPickupDetail
{
    public const MAX_MEMBERS = 50;
    public const MAX_EVENTS = 50;

    /** @var int */ private $pickupId;
    /** @var string */ private $stationId;
    /** @var string */ private $state;
    /** @var string */ private $scheduledDate;
    /** @var string */ private $interval;
    /** @var bool */ private $loaders;
    /** @var string */ private $compositionJson;
    /** @var string */ private $compositionSha256;
    /** @var int */ private $shipmentCount;
    /** @var int */ private $totalWeightGrams;
    /** @var int */ private $totalVolumeCubicMillimeters;
    /** @var DateTimeImmutable */ private $createdAt;
    /** @var DateTimeImmutable */ private $updatedAt;
    /** @var CourierPickupDetailMember[] */ private $members;
    /** @var CourierPickupStateEvent[] */ private $events;

    /**
     * @param CourierPickupDetailMember[] $members
     * @param CourierPickupStateEvent[]   $events
     */
    public function __construct(
        int $pickupId,
        string $stationId,
        string $state,
        string $scheduledDate,
        string $interval,
        bool $loaders,
        string $compositionJson,
        string $compositionSha256,
        int $shipmentCount,
        int $totalWeightGrams,
        int $totalVolumeCubicMillimeters,
        DateTimeImmutable $createdAt,
        DateTimeImmutable $updatedAt,
        array $members,
        array $events
    ) {
        if (
            1 > $pickupId
            || '' === trim($stationId)
            || 191 < strlen($stationId)
            || 1 !== preg_match('/^\d{4}-\d{2}-\d{2}$/', $scheduledDate)
            || '' === trim($interval)
            || '' === $compositionJson
            || 1 !== preg_match('/^[a-f0-9]{64}$/', $compositionSha256)
            || ! hash_equals($compositionSha256, hash('sha256', $compositionJson))
            || 1 > $shipmentCount
            || self::MAX_MEMBERS < $shipmentCount
            || $shipmentCount !== count($members)
            || 1 > $totalWeightGrams
            || 1 > $totalVolumeCubicMillimeters
            || [] === $events
            || self::MAX_EVENTS < count($events)
        ) {
            throw new InvalidArgumentException('Courier pickup detail is invalid.');
        }
        CourierPickupState::fromString($state);
        $memberWeight = 0;
        $memberVolume = 0;
        foreach ($members as $member) {
            if (! $member instanceof CourierPickupDetailMember) {
                throw new InvalidArgumentException('Courier pickup detail members are invalid.');
            }
            if (! hash_equals($stationId, $member->stationId())) {
                throw new InvalidArgumentException('Courier pickup detail member station is invalid.');
            }
            $memberWeight += $member->totalWeightGrams();
            $memberVolume += $member->totalVolumeCubicMillimeters();
        }
        $previousSequence = 0;
        foreach ($events as $event) {
            if (! $event instanceof CourierPickupStateEvent) {
                throw new InvalidArgumentException('Courier pickup detail events are invalid.');
            }
            if ($event->sequence() <= $previousSequence) {
                throw new InvalidArgumentException('Courier pickup detail events are not ordered.');
            }
            $previousSequence = $event->sequence();
        }
        if ($totalWeightGrams !== $memberWeight || $totalVolumeCubicMillimeters !== $memberVolume) {
            throw new InvalidArgumentException('Courier pickup detail totals do not match its members.');
        }
        $this->pickupId = $pickupId;
        $this->stationId = $stationId;
        $this->state = $state;
        $this->scheduledDate = $scheduledDate;
        $this->interval = $interval;
        $this->loaders = $loaders;
        $this->compositionJson = $compositionJson;
        $this->compositionSha256 = $compositionSha256;
        $this->shipmentCount = $shipmentCount;
        $this->totalWeightGrams = $totalWeightGrams;
        $this->totalVolumeCubicMillimeters = $totalVolumeCubicMillimeters;
        $this->createdAt = $createdAt;
        $this->updatedAt = $updatedAt;
        $this->members = array_values($members);
        $this->events = array_values($events);
    }

    public function pickupId(): int
    {
        return $this->pickupId;
    }
    public function stationId(): string
    {
        return $this->stationId;
    }
    public function state(): string
    {
        return $this->state;
    }
    public function scheduledDate(): string
    {
        return $this->scheduledDate;
    }
    public function interval(): string
    {
        return $this->interval;
    }
    public function hasLoaders(): bool
    {
        return $this->loaders;
    }
    public function compositionJson(): string
    {
        return $this->compositionJson;
    }
    public function compositionSha256(): string
    {
        return $this->compositionSha256;
    }
    public function shipmentCount(): int
    {
        return $this->shipmentCount;
    }
    public function totalWeightGrams(): int
    {
        return $this->totalWeightGrams;
    }
    public function totalVolumeCubicMillimeters(): int
    {
        return $this->totalVolumeCubicMillimeters;
    }
    public function createdAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }
    public function updatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }
    /** @return CourierPickupDetailMember[] */
    public function members(): array
    {
        return $this->members;
    }
    /** @return CourierPickupStateEvent[] */
    public function events(): array
    {
        return $this->events;
    }
}
