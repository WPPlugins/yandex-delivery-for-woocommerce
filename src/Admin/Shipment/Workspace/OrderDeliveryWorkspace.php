<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Shipment\Workspace;

use InvalidArgumentException;

/** Immutable merchant-safe order delivery projection from frozen evidence. */
final class OrderDeliveryWorkspace
{
    /** @var OrderDeliveryLeg[] */ private $legs;
    /** @var string[] */ private $readinessIssues;

    /**
     * @param OrderDeliveryLeg[] $legs
     * @param string[]           $readinessIssues
     */
    public function __construct(array $legs, array $readinessIssues)
    {
        foreach ($legs as $leg) {
            if (! $leg instanceof OrderDeliveryLeg) {
                throw new InvalidArgumentException('Delivery workspace accepts typed legs only.');
            }
        }
        $this->legs = array_values($legs);
        $this->readinessIssues = array_values(array_unique($readinessIssues));
    }

    /** @return OrderDeliveryLeg[] */
    public function legs(): array
    {
        return $this->legs;
    }

    /** @return string[] */
    public function readinessIssues(): array
    {
        return $this->readinessIssues;
    }

    public function isReady(): bool
    {
        return [] !== $this->legs && [] === $this->readinessIssues;
    }

    public function mode(): ?string
    {
        return [] === $this->legs ? null : $this->legs[0]->mode();
    }

    public function destination(): ?string
    {
        return [] === $this->legs ? null : $this->legs[0]->destination();
    }

    public function totalPriceMinorUnits(): int
    {
        $total = 0;
        foreach ($this->legs as $leg) {
            $total += $leg->priceMinorUnits();
        }

        return $total;
    }

    public function estimatedDays(): ?int
    {
        $maximum = 0;
        foreach ($this->legs as $leg) {
            if (null === $leg->estimatedDays()) {
                return null;
            }
            $maximum = max($maximum, $leg->estimatedDays());
        }

        return [] === $this->legs ? null : $maximum;
    }

    public function hasMultipleWarehouses(): bool
    {
        $warehouses = [];
        foreach ($this->legs as $leg) {
            if (null !== $leg->warehouse()) {
                $warehouses[ $leg->warehouse() ] = true;
            }
        }

        return 1 < count($warehouses);
    }
}
