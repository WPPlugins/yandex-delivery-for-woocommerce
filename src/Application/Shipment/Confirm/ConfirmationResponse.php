<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Shipment\Confirm;

use InvalidArgumentException;

/** A response whose request ID was observed directly from the provider. */
final class ConfirmationResponse
{
    /** @var string */
    private $requestId;

    /** @var string */
    private $evidence;

    /** @var string|null */
    private $trackingUrl;

    /** @var string|null */
    private $logisticsStatus;

    public function __construct(
        string $requestId,
        string $evidence,
        ?string $trackingUrl = null,
        ?string $logisticsStatus = null
    ) {
        if ('' === trim($requestId) || '' === trim($evidence)) {
            throw new InvalidArgumentException('Confirmation response requires a request ID and evidence.');
        }
        if (
            (null !== $trackingUrl && '' === trim($trackingUrl))
            || (null !== $logisticsStatus && '' === trim($logisticsStatus))
        ) {
            throw new InvalidArgumentException('Tracking URL and logistics status must be non-blank when provided.');
        }

        $this->requestId       = $requestId;
        $this->evidence        = $evidence;
        $this->trackingUrl     = $trackingUrl;
        $this->logisticsStatus = $logisticsStatus;
    }

    public function getRequestId(): string
    {
        return $this->requestId;
    }

    public function getEvidence(): string
    {
        return $this->evidence;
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
