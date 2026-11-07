<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Dto;

use Yandex\Delivery\WooCommerce\Domain\Policy\PaymentDecision;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\Parcel;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\ShipmentKey;

/**
 * Typed core request for creating a shipment offer.
 */
final class CreateShipmentRequest
{
    /** @var ShipmentKey */
    private $shipmentKey;

    /** @var QuoteSnapshot */
    private $quote;

    /** @var Parcel[] */
    private $parcels;

    /** @var string */
    private $operatorRequestId;

    /** @var PaymentDecision */
    private $paymentDecision;

    /** @var CreateShipmentData */
    private $shipmentData;

    /**
     * @param Parcel[]              $parcels
     */
    public function __construct(
        ShipmentKey $shipmentKey,
        QuoteSnapshot $quote,
        array $parcels,
        string $operatorRequestId,
        PaymentDecision $paymentDecision,
        CreateShipmentData $shipmentData
    ) {
        if ([] === $parcels || '' === trim($operatorRequestId)) {
            throw new \InvalidArgumentException('Parcels and operator request ID are required.');
        }

        $this->shipmentKey       = $shipmentKey;
        $this->quote             = $quote;
        $this->parcels           = array_values($parcels);
        $this->operatorRequestId = $operatorRequestId;
        $this->paymentDecision   = $paymentDecision;
        $this->shipmentData      = $shipmentData;
    }

    public function getShipmentKey(): ShipmentKey
    {
        return $this->shipmentKey;
    }

    public function getQuote(): QuoteSnapshot
    {
        return $this->quote;
    }

    /** @return Parcel[] */
    public function getParcels(): array
    {
        return $this->parcels;
    }

    public function getOperatorRequestId(): string
    {
        return $this->operatorRequestId;
    }

    public function getPaymentDecision(): PaymentDecision
    {
        return $this->paymentDecision;
    }

    public function getShipmentData(): CreateShipmentData
    {
        return $this->shipmentData;
    }
}
