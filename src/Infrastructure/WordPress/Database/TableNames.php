<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database;

use InvalidArgumentException;

/**
 * Builds plugin table names for the current WordPress database prefix.
 */
final class TableNames
{
    /** @var string */
    private $prefix;

    public function __construct(string $prefix)
    {
        $this->prefix = self::validatedIdentifier($prefix);
    }

    public static function validatedIdentifier(string $value): string
    {
        if (1 !== preg_match('/^[A-Za-z0-9_]+$/D', $value)) {
            throw new InvalidArgumentException('Database table identifier is invalid.');
        }

        return $value;
    }

    public function shipments(): string
    {
        return $this->prefix . 'ydwc_shipments';
    }

    public function shipmentOffers(): string
    {
        return $this->prefix . 'ydwc_shipment_offers';
    }

    public function shipmentEvents(): string
    {
        return $this->prefix . 'ydwc_shipment_events';
    }

    public function shipmentExecutionEvents(): string
    {
        return $this->shipments() . '_events';
    }

    public function shipmentInputs(): string
    {
        return $this->prefix . 'ydwc_shipment_inputs';
    }

    public function shipmentConfirmations(): string
    {
        return $this->prefix . 'ydwc_shipment_confirmations';
    }

    public function shipmentStatusPolling(): string
    {
        return $this->prefix . 'ydwc_shipment_status_polling';
    }

    public function shipmentCancellations(): string
    {
        return $this->prefix . 'ydwc_shipment_cancellations';
    }

    public function documentJobs(): string
    {
        return $this->prefix . 'ydwc_document_jobs';
    }

    public function placePlans(): string
    {
        return $this->prefix . 'ydwc_place_plans';
    }

    public function shipmentPlaces(): string
    {
        return $this->prefix . 'ydwc_shipment_places';
    }

    public function shipmentPlaceItems(): string
    {
        return $this->prefix . 'ydwc_shipment_place_items';
    }

    public function warehouses(): string
    {
        return $this->prefix . 'ydwc_warehouses';
    }

    public function warehouseProvisioning(): string
    {
        return $this->prefix . 'ydwc_warehouse_provisioning';
    }

    public function courierPickups(): string
    {
        return $this->prefix . 'ydwc_courier_pickups';
    }

    public function courierPickupShipments(): string
    {
        return $this->prefix . 'ydwc_courier_pickup_shipments';
    }

    public function courierPickupEvents(): string
    {
        return $this->prefix . 'ydwc_courier_pickup_events';
    }

    /** @return string[] */
    public function all(): array
    {
        return [
            $this->shipments(),
            $this->shipmentOffers(),
            $this->shipmentEvents(),
            $this->shipmentExecutionEvents(),
            $this->shipmentInputs(),
            $this->shipmentConfirmations(),
            $this->shipmentStatusPolling(),
            $this->shipmentCancellations(),
            $this->documentJobs(),
            $this->placePlans(),
            $this->shipmentPlaces(),
            $this->shipmentPlaceItems(),
            $this->warehouses(),
            $this->warehouseProvisioning(),
            $this->courierPickups(),
            $this->courierPickupShipments(),
            $this->courierPickupEvents(),
        ];
    }
}
