<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Dto;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\MoneyRUB;

/** Semantic data required to create one shipment. */
final class CreateShipmentData
{
    /** @var string */
    private $sourcePlatformStationId;

    /** @var Recipient */
    private $recipient;

    /** @var DeliveryDestination */
    private $destination;

    /** @var MoneyRUB */
    private $deliveryCost;

    /** @var ShipmentItem[] */
    private $items;

    /** @var ShipmentPlace[] */
    private $places;

    /** @var bool */
    private $partialRefusal;

    /**
     * @param ShipmentItem[]  $items
     * @param ShipmentPlace[] $places
     */
    public function __construct(
        string $sourcePlatformStationId,
        Recipient $recipient,
        DeliveryDestination $destination,
        MoneyRUB $deliveryCost,
        array $items,
        array $places,
        bool $partialRefusal = false
    ) {
        if ('' === trim($sourcePlatformStationId)) {
            throw new InvalidArgumentException('Source platform station ID is required.');
        }
        if ([] === $items || [] === $places) {
            throw new InvalidArgumentException('Shipment items and places are required.');
        }

        $barcodes = [];
        foreach ($places as $place) {
            if (! $place instanceof ShipmentPlace) {
                throw new InvalidArgumentException('Shipment place is invalid.');
            }
            if (isset($barcodes[ $place->getBarcode() ])) {
                throw new InvalidArgumentException('Shipment place barcode must be unique.');
            }
            $barcodes[ $place->getBarcode() ] = true;
        }
        foreach ($items as $item) {
            if (! $item instanceof ShipmentItem || ! isset($barcodes[ $item->getPlaceBarcode() ])) {
                throw new InvalidArgumentException('Shipment item or place assignment is invalid.');
            }
            if (DeliveryDestination::PICKUP !== $destination->getType() && $item->isFittingRequired()) {
                throw new InvalidArgumentException('Fitting is available only for pickup shipments.');
            }
        }
        if (DeliveryDestination::PICKUP !== $destination->getType() && $partialRefusal) {
            throw new InvalidArgumentException('Partial refusal is available only for pickup shipments.');
        }

        $this->sourcePlatformStationId = $sourcePlatformStationId;
        $this->recipient               = $recipient;
        $this->destination             = $destination;
        $this->deliveryCost            = $deliveryCost;
        $this->items                   = array_values($items);
        $this->places                  = array_values($places);
        $this->partialRefusal          = $partialRefusal;
    }

    public function getSourcePlatformStationId(): string
    {
        return $this->sourcePlatformStationId;
    }

    public function getRecipient(): Recipient
    {
        return $this->recipient;
    }

    public function getDestination(): DeliveryDestination
    {
        return $this->destination;
    }

    public function getDeliveryCost(): MoneyRUB
    {
        return $this->deliveryCost;
    }

    /** @return ShipmentItem[] */
    public function getItems(): array
    {
        return $this->items;
    }

    /** @return ShipmentPlace[] */
    public function getPlaces(): array
    {
        return $this->places;
    }

    public function isPartialRefusalAllowed(): bool
    {
        return $this->partialRefusal;
    }
}
