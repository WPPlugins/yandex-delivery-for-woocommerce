<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Customer\Delivery;

use InvalidArgumentException;

/** Explicit public allowlist. It contains no order, customer, provider or package identity. */
final class CustomerDeliveryView
{
    /** @var string */ private $mode;
    /** @var string */ private $modeLabel;
    /** @var int|null */ private $estimatedDays;
    /** @var CustomerDeliveryLeg[] */ private $legs;

    /** @param CustomerDeliveryLeg[] $legs */
    public function __construct(string $mode, string $modeLabel, ?int $estimatedDays, array $legs)
    {
        if (! in_array($mode, [ 'courier', 'pickup' ], true) || '' === trim($modeLabel)) {
            throw new InvalidArgumentException('Customer delivery mode is invalid.');
        }
        if (null !== $estimatedDays && 0 > $estimatedDays) {
            throw new InvalidArgumentException('Customer delivery estimate is invalid.');
        }
        if (1 > count($legs) || 3 < count($legs)) {
            throw new InvalidArgumentException('Customer delivery leg count is invalid.');
        }
        foreach ($legs as $leg) {
            if (! $leg instanceof CustomerDeliveryLeg) {
                throw new InvalidArgumentException('Customer delivery view accepts typed legs only.');
            }
        }
        $this->mode = $mode;
        $this->modeLabel = $modeLabel;
        $this->estimatedDays = $estimatedDays;
        $this->legs = array_values($legs);
    }

    public function mode(): string
    {
        return $this->mode;
    }
    public function modeLabel(): string
    {
        return $this->modeLabel;
    }
    public function estimatedDays(): ?int
    {
        return $this->estimatedDays;
    }
    public function legCount(): int
    {
        return count($this->legs);
    }

    /** @return CustomerDeliveryLeg[] */
    public function legs(): array
    {
        return $this->legs;
    }
}
