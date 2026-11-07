<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Shipment\Handoff;

final class ShipmentHandoffRejection
{
    /** @var int */ private $shippingItemId;
    /** @var string */ private $errorCode;
    public function __construct(int $shippingItemId, string $errorCode)
    {
        if (0 >= $shippingItemId || ! in_array($errorCode, ShipmentInputRuntime::SAFE_ERROR_CODES, true)) {
            throw new \InvalidArgumentException('Shipment handoff rejection is invalid.');
        }
        $this->shippingItemId = $shippingItemId;
        $this->errorCode = $errorCode;
    }
    public function getShippingItemId(): int
    {
        return $this->shippingItemId;
    }
    public function getErrorCode(): string
    {
        return $this->errorCode;
    }
}
