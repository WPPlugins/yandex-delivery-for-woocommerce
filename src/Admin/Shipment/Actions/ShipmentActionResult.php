<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Shipment\Actions;

final class ShipmentActionResult
{
    /** @var bool */
    private $authorized;

    /** @var bool */
    private $performed;

    /** @var string|null */
    private $errorCode;

    /** @var ShipmentActionAvailability|null */
    private $availability;

    public function __construct(
        bool $authorized,
        bool $performed,
        ?string $errorCode,
        ?ShipmentActionAvailability $availability
    ) {
        $this->authorized   = $authorized;
        $this->performed    = $performed;
        $this->errorCode    = $errorCode;
        $this->availability = $availability;
    }

    public function isAuthorized(): bool
    {
        return $this->authorized;
    }

    public function wasPerformed(): bool
    {
        return $this->performed;
    }

    public function getErrorCode(): ?string
    {
        return $this->errorCode;
    }

    public function getAvailability(): ?ShipmentActionAvailability
    {
        return $this->availability;
    }
}
