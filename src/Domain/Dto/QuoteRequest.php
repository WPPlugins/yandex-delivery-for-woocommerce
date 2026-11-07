<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Dto;

use Yandex\Delivery\WooCommerce\Domain\ValueObject\MoneyRUB;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\PackageScope;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\Parcel;
use Yandex\Delivery\WooCommerce\Domain\Policy\PaymentDecision;

/**
 * Normalized core request for a package quote.
 */
final class QuoteRequest
{
    /** @var PackageScope */
    private $scope;

    /** @var Parcel[] */
    private $parcels;

    /** @var MoneyRUB */
    private $declaredValue;

    /** @var string */
    private $destinationFingerprint;

    /** @var string */
    private $sourcePlatformStationId;

    /** @var DeliveryDestination */
    private $destination;

    /** @var PaymentDecision */
    private $paymentDecision;

    /** @var MoneyRUB */
    private $clientPrice;

    /** @var string|null */
    private $courierAddressLine;

    /**
     * @param Parcel[] $parcels
     */
    public function __construct(
        PackageScope $scope,
        array $parcels,
        MoneyRUB $declaredValue,
        string $destinationFingerprint,
        string $sourcePlatformStationId = '',
        ?DeliveryDestination $destination = null,
        ?PaymentDecision $paymentDecision = null,
        ?MoneyRUB $clientPrice = null,
        ?string $courierAddressLine = null
    ) {
        $rawSource             = $sourcePlatformStationId;
        $rawDestination        = $destination;
        $rawPayment            = $paymentDecision;
        $rawClientPrice        = $clientPrice;
        $rawCourierAddressLine = null === $courierAddressLine ? null : trim($courierAddressLine);
        $sourcePlatformStationId = '';
        $destination             = null;
        $paymentDecision         = null;
        $clientPrice             = null;
        if ([] === $parcels) {
            throw new \InvalidArgumentException('At least one parcel is required.');
        }

        if ('' === $destinationFingerprint) {
            throw new \InvalidArgumentException('Destination fingerprint is required.');
        }

        if ('' === trim($rawSource) || null === $rawDestination || null === $rawPayment) {
            throw new \InvalidArgumentException('Typed source and destination are required.');
        }

        if (DeliveryDestination::COURIER === $rawDestination->getType()) {
            if (null === $rawCourierAddressLine || '' === $rawCourierAddressLine) {
                throw new \InvalidArgumentException('Courier quote destination address is required.');
            }
        } elseif (null !== $rawCourierAddressLine) {
            throw new \InvalidArgumentException('Pickup quote destination cannot include a courier address.');
        }

        if (PaymentDecision::CARD_ON_RECEIPT === $rawPayment->getValue() && null === $rawClientPrice) {
            throw new \InvalidArgumentException('Card-on-receipt quote client price is required.');
        }

        $this->scope                    = $scope;
        $this->parcels                  = array_values($parcels);
        $this->declaredValue            = $declaredValue;
        $this->destinationFingerprint   = $destinationFingerprint;
        $this->sourcePlatformStationId  = $rawSource;
        $this->destination              = $rawDestination;
        $this->paymentDecision          = $rawPayment;
        $this->clientPrice              = PaymentDecision::PREPAID === $rawPayment->getValue()
            ? MoneyRUB::zero()
            : ($rawClientPrice ?? MoneyRUB::zero());
        $this->courierAddressLine       = $rawCourierAddressLine;
    }

    public function getScope(): PackageScope
    {
        return $this->scope;
    }

    /** @return Parcel[] */
    public function getParcels(): array
    {
        return $this->parcels;
    }

    public function getDeclaredValue(): MoneyRUB
    {
        return $this->declaredValue;
    }

    public function getDestinationFingerprint(): string
    {
        return $this->destinationFingerprint;
    }

    public function getSourcePlatformStationId(): string
    {
        return $this->sourcePlatformStationId;
    }

    public function getDestination(): DeliveryDestination
    {
        return $this->destination;
    }

    public function getPaymentDecision(): PaymentDecision
    {
        return $this->paymentDecision;
    }

    public function getClientPrice(): MoneyRUB
    {
        return $this->clientPrice;
    }

    public function getCourierAddressLine(): ?string
    {
        return $this->courierAddressLine;
    }
}
