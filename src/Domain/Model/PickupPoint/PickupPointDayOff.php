<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Model\PickupPoint;

use InvalidArgumentException;

/** One provider-declared non-working calendar day. */
final class PickupPointDayOff
{
    /** @var int */
    private $timestamp;

    /** @var string */
    private $dateUtc;

    public function __construct(int $timestamp, string $dateUtc)
    {
        if (0 > $timestamp || '' === trim($dateUtc)) {
            throw new InvalidArgumentException('Pickup point day off is invalid.');
        }

        $this->timestamp = $timestamp;
        $this->dateUtc   = trim($dateUtc);
    }

    public function getTimestamp(): int
    {
        return $this->timestamp;
    }

    public function getDateUtc(): string
    {
        return $this->dateUtc;
    }
}
