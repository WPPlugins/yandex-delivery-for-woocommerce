<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Dto;

/**
 * Typed outcome of reconciling an uncertain create or confirm operation.
 */
final class ReconciliationResult
{
    public const NOT_FOUND              = 'NOT_FOUND';
    public const OFFER_RECOVERED        = 'OFFER_RECOVERED';
    public const CONFIRMED              = 'CONFIRMED';
    public const MANUAL_ACTION_REQUIRED = 'MANUAL_ACTION_REQUIRED';

    /** @var string */
    private $outcome;

    /** @var Offer|null */
    private $offer;

    /** @var ConfirmedShipment|null */
    private $confirmedShipment;

    private ?string $sourceStationId;

    private function __construct(
        string $outcome,
        ?Offer $offer,
        ?ConfirmedShipment $confirmedShipment,
        ?string $sourceStationId = null
    ) {
        $this->outcome           = $outcome;
        $this->offer             = $offer;
        $this->confirmedShipment = $confirmedShipment;
        $this->sourceStationId = $sourceStationId;
    }

    public static function notFound(): self
    {
        return new self(self::NOT_FOUND, null, null);
    }

    public static function offerRecovered(Offer $offer): self
    {
        return new self(self::OFFER_RECOVERED, $offer, null);
    }

    public static function confirmed(ConfirmedShipment $shipment, ?string $sourceStationId = null): self
    {
        return new self(self::CONFIRMED, null, $shipment, $sourceStationId);
    }

    public function getSourceStationId(): ?string
    {
        return $this->sourceStationId;
    }

    public static function manualActionRequired(): self
    {
        return new self(self::MANUAL_ACTION_REQUIRED, null, null);
    }

    public function getOutcome(): string
    {
        return $this->outcome;
    }

    public function getOffer(): ?Offer
    {
        return $this->offer;
    }

    public function getConfirmedShipment(): ?ConfirmedShipment
    {
        return $this->confirmedShipment;
    }
}
