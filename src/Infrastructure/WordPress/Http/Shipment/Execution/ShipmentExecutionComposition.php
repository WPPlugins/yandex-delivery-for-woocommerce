<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\Shipment\Execution;

use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Shipment\Handoff\ShipmentInputRuntime;
use Yandex\Delivery\WooCommerce\Ports\CourierPickupApi;
use Yandex\Delivery\WooCommerce\Ports\DeliveryApi;
use Yandex\Delivery\WooCommerce\Ports\PickupPointApi;
use Yandex\Delivery\WooCommerce\Ports\ShipmentDocumentApi;
use Yandex\Delivery\WooCommerce\Ports\WarehouseApi;

/**
 * The deliberately small shipment boundary exposed to WordPress consumers.
 *
 * It owns no construction work: the factory supplies the one input and
 * execution runtime, and the accessors only return those identities.
 */
final class ShipmentExecutionComposition
{
    /** @var ShipmentInputRuntime */
    private $inputs;

    /** @var ShipmentExecutionRuntime */
    private $execution;

    /** @var DeliveryApi */
    private $deliveryApi;

    /** @var ShipmentDocumentApi */
    private $documentApi;

    /** @var CourierPickupApi */
    private $courierPickupApi;

    /** @var WarehouseApi */
    private $warehouseApi;

    /** @var PickupPointApi */
    private $pickupPointApi;

    public function __construct(
        ShipmentInputRuntime $inputs,
        ShipmentExecutionRuntime $execution,
        DeliveryApi $deliveryApi,
        ShipmentDocumentApi $documentApi,
        CourierPickupApi $courierPickupApi,
        WarehouseApi $warehouseApi,
        PickupPointApi $pickupPointApi
    ) {
        $this->inputs = $inputs;
        $this->execution = $execution;
        $this->deliveryApi = $deliveryApi;
        $this->documentApi = $documentApi;
        $this->courierPickupApi = $courierPickupApi;
        $this->warehouseApi = $warehouseApi;
        $this->pickupPointApi = $pickupPointApi;
    }

    public function inputs(): ShipmentInputRuntime
    {
        return $this->inputs;
    }

    public function execution(): ShipmentExecutionRuntime
    {
        return $this->execution;
    }

    public function deliveryApi(): DeliveryApi
    {
        return $this->deliveryApi;
    }

    public function documentApi(): ShipmentDocumentApi
    {
        return $this->documentApi;
    }

    public function courierPickupApi(): CourierPickupApi
    {
        return $this->courierPickupApi;
    }

    public function warehouseApi(): WarehouseApi
    {
        return $this->warehouseApi;
    }

    public function pickupPointApi(): PickupPointApi
    {
        return $this->pickupPointApi;
    }
}
