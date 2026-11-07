<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Dto;

use InvalidArgumentException;

/**
 * Confirmed external shipment identity and tracking data.
 */
final class ConfirmedShipment
{
    /** @var string */
    private $requestId;

    /** @var string|null */
    private $trackingUrl;

    /** @var string|null */
    private $logisticsStatus;

    public function __construct(string $requestId, ?string $trackingUrl = null, ?string $logisticsStatus = null)
    {
        if ('' === trim($requestId)) {
            throw new InvalidArgumentException('Confirmed shipment request ID is required.');
        }

        $this->requestId       = $requestId;
        $this->trackingUrl     = $trackingUrl;
        $this->logisticsStatus = $logisticsStatus;
    }

    public function getRequestId(): string
    {
        return $this->requestId;
    }

    public function getTrackingUrl(): ?string
    {
        return $this->trackingUrl;
    }

    public function getLogisticsStatus(): ?string
    {
        return $this->logisticsStatus;
    }
}
