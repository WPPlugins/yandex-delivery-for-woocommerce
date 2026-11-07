<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Dto;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\ShipmentKey;

/**
 * Typed core request for confirming a persisted offer.
 */
final class ConfirmShipmentRequest
{
    /** @var ShipmentKey */
    private $shipmentKey;

    /** @var string */
    private $operatorRequestId;

    /** @var string */
    private $offerId;

    public function __construct(ShipmentKey $shipmentKey, string $operatorRequestId, string $offerId)
    {
        if ('' === trim($operatorRequestId) || '' === trim($offerId)) {
            throw new InvalidArgumentException('Operator request and offer IDs are required.');
        }

        $this->shipmentKey       = $shipmentKey;
        $this->operatorRequestId = $operatorRequestId;
        $this->offerId           = $offerId;
    }

    public function getShipmentKey(): ShipmentKey
    {
        return $this->shipmentKey;
    }

    public function getOperatorRequestId(): string
    {
        return $this->operatorRequestId;
    }

    public function getOfferId(): string
    {
        return $this->offerId;
    }
}
