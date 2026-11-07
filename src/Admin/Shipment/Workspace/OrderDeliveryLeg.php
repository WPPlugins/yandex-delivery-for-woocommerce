<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Shipment\Workspace;

/** One customer choice projected to one actual shipment leg. */
final class OrderDeliveryLeg
{
    /** @var string */ private $mode;
    /** @var string */ private $destination;
    /** @var string|null */ private $warehouse;
    /** @var int */ private $priceMinorUnits;
    /** @var int|null */ private $estimatedDays;

    public function __construct(
        string $mode,
        string $destination,
        ?string $warehouse,
        int $priceMinorUnits,
        ?int $estimatedDays
    ) {
        $this->mode            = $mode;
        $this->destination     = $destination;
        $this->warehouse      = $warehouse;
        $this->priceMinorUnits = $priceMinorUnits;
        $this->estimatedDays   = $estimatedDays;
    }

    public function mode(): string
    {
        return $this->mode;
    }

    public function destination(): string
    {
        return $this->destination;
    }

    public function warehouse(): ?string
    {
        return $this->warehouse;
    }

    public function priceMinorUnits(): int
    {
        return $this->priceMinorUnits;
    }

    public function estimatedDays(): ?int
    {
        return $this->estimatedDays;
    }
}
