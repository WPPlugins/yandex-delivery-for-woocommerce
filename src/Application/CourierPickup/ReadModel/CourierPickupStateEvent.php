<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\CourierPickup\ReadModel;

use DateTimeImmutable;
use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Domain\Model\CourierPickupState;

/** One local lifecycle event, ordered by the persisted event sequence. */
final class CourierPickupStateEvent
{
    /** @var int */ private $sequence;
    /** @var string */ private $state;
    /** @var DateTimeImmutable */ private $createdAt;

    public function __construct(int $sequence, string $state, DateTimeImmutable $createdAt)
    {
        if (1 > $sequence) {
            throw new InvalidArgumentException('Courier pickup event sequence is invalid.');
        }
        CourierPickupState::fromString($state);
        $this->sequence = $sequence;
        $this->state = $state;
        $this->createdAt = $createdAt;
    }

    public function sequence(): int
    {
        return $this->sequence;
    }
    public function state(): string
    {
        return $this->state;
    }
    public function createdAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }
}
