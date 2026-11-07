<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Dto\CourierPickup;

use InvalidArgumentException;

/**
 * Station-local courier collection request.
 *
 * Date and interval remain provider-facing strings: this boundary must not
 * reinterpret a station's local schedule in a PHP or WordPress timezone.
 */
final class CreatePickupRequest
{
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

    public function __construct(
        string $stationId,
        string $date,
        string $interval,
        string $volumeM3,
        int $weight,
        bool $loaders
    ) {
        if ('' === trim($stationId) || '' === trim($date) || '' === trim($interval)) {
            throw new InvalidArgumentException('Pickup station, local date and interval are required.');
        }
        $intervalParts = explode('-', $interval, 2);
        if (2 !== count($intervalParts) || '' === trim($intervalParts[0]) || '' === trim($intervalParts[1])) {
            throw new InvalidArgumentException('Pickup local interval must contain from and to values.');
        }
        if (1 !== preg_match('/^(?:0|[1-9][0-9]*)(?:\.[0-9]+)?$/D', $volumeM3)) {
            throw new InvalidArgumentException('Pickup volume must be a decimal string.');
        }
        if (0 > $weight || 1000000000 < $weight) {
            throw new InvalidArgumentException('Pickup weight must be between 0 and 1000000000.');
        }

        $this->stationId = $stationId;
        $this->date      = $date;
        $this->interval  = $interval;
        $this->volumeM3  = $volumeM3;
        $this->weight    = $weight;
        $this->loaders   = $loaders;
    }

    public function getStationId(): string
    {
        return $this->stationId;
    }

    public function getDate(): string
    {
        return $this->date;
    }

    public function getPickupLocalDate(): string
    {
        return $this->date;
    }

    public function getInterval(): string
    {
        return $this->interval;
    }

    /** @return array{from: string, to: string} */
    public function getPickupLocalTimeInterval(): array
    {
        $parts = explode('-', $this->interval, 2);

        return [
            'from' => trim($parts[0]),
            'to'   => trim($parts[1]),
        ];
    }

    public function getVolumeM3(): string
    {
        return $this->volumeM3;
    }

    public function getWeight(): int
    {
        return $this->weight;
    }

    public function getWeightGrams(): int
    {
        return $this->weight;
    }

    public function hasLoaders(): bool
    {
        return $this->loaders;
    }

    public function areLoadersRequired(): bool
    {
        return $this->loaders;
    }
}
