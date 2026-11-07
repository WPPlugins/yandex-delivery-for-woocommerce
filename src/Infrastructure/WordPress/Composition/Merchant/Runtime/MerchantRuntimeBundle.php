<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Composition\Merchant\Runtime;

use Yandex\Delivery\WooCommerce\Admin\Onboarding\Warehouse\WarehouseSetupController;
use Yandex\Delivery\WooCommerce\Admin\Security\AdminMutationGuard;
use Yandex\Delivery\WooCommerce\Admin\Shipment\Actions\ShipmentActionController;
use Yandex\Delivery\WooCommerce\Admin\Warehouse\Dropoff\Endpoint\MerchantDropoffEndpoint;
use Yandex\Delivery\WooCommerce\Application\CourierPickup\Lifecycle\CourierPickupLifecycle;
use Yandex\Delivery\WooCommerce\Application\CourierPickup\Batch\PickupBatchService;
use Yandex\Delivery\WooCommerce\Application\CourierPickup\Selection\PickupSelectionService;
use Yandex\Delivery\WooCommerce\Application\Document\Runtime\DocumentRuntime;
use Yandex\Delivery\WooCommerce\Application\Shipment\PlacePlan\MerchantPlacePlanRuntime;
use Yandex\Delivery\WooCommerce\Application\Shipment\Runtime\ShipmentRuntimeConfiguration;
use Yandex\Delivery\WooCommerce\Application\Warehouse\Sync\SyncWarehouses;
use Yandex\Delivery\WooCommerce\Application\Warehouse\Manage\ManageWarehouse;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Shipment\Handoff\ShipmentInputRuntime;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Shipment\Handoff\OrderPaymentSaveHandler;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\ActionScheduler\ShipmentCreate\{
    ActionSchedulerShipmentCreateEnqueuer,
};
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\ActionScheduler\ShipmentStatus\ShipmentStatusRuntime;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\Shipment\Execution\ShipmentExecutionRuntime;
use Yandex\Delivery\WooCommerce\Module\Runtime\ActionSchedulerRuntime;
use Yandex\Delivery\WooCommerce\Ports\WarehouseRepository;
use Yandex\Delivery\WooCommerce\Ports\CourierPickupHistoryRepository;
use Yandex\Delivery\WooCommerce\Ports\CourierPickupLocalIdentityReader;
use Yandex\Delivery\WooCommerce\Ports\ShipmentRepository;

/** Immutable public aggregate for merchant runtime services. */
final class MerchantRuntimeBundle
{
    /** @var ActionSchedulerRuntime */ private $actionScheduler;
    /** @var ShipmentInputRuntime */ private $shipmentInputs;
    /** @var ShipmentExecutionRuntime */ private $shipmentExecution;
    /** @var ActionSchedulerShipmentCreateEnqueuer */ private $shipmentCreateEnqueuer;
    /** @var ShipmentActionController */ private $shipmentActions;
    /** @var DocumentRuntime */ private $documents;
    /** @var ShipmentStatusRuntime */ private $shipmentStatuses;
    /** @var CourierPickupLifecycle */ private $courierPickups;
    /** @var CourierPickupHistoryRepository */ private $courierPickupHistory;
    /** @var SyncWarehouses */ private $warehouseSync;
    /** @var ManageWarehouse */ private $warehouseManager;
    /** @var MerchantPlacePlanRuntime */ private $placePlans;
    /** @var WarehouseSetupController */ private $warehouseSetup;
    /** @var ShipmentRuntimeConfiguration */ private $configuration;
    /** @var AdminMutationGuard */ private $mutationGuard;
    /** @var MerchantDropoffEndpoint */ private $dropoff;
    /** @var MerchantOrderPanel */ private $orderPanel;
    /** @var ShipmentRepository */ private $shipments;
    /** @var WarehouseRepository */ private $warehouses;
    /** @var PickupSelectionService|null */ private $pickupSelection;
    /** @var PickupBatchService|null */ private $pickupBatch;
    /** @var CourierPickupLocalIdentityReader|null */ private $pickupIdentities;
    /** @var OrderPaymentSaveHandler|null */ private $orderPaymentSave;

    public function __construct(
        ActionSchedulerRuntime $actionScheduler,
        ShipmentInputRuntime $shipmentInputs,
        ShipmentExecutionRuntime $shipmentExecution,
        ActionSchedulerShipmentCreateEnqueuer $shipmentCreateEnqueuer,
        ShipmentActionController $shipmentActions,
        DocumentRuntime $documents,
        ShipmentStatusRuntime $shipmentStatuses,
        CourierPickupLifecycle $courierPickups,
        CourierPickupHistoryRepository $courierPickupHistory,
        SyncWarehouses $warehouseSync,
        ManageWarehouse $warehouseManager,
        MerchantPlacePlanRuntime $placePlans,
        WarehouseSetupController $warehouseSetup,
        ShipmentRuntimeConfiguration $configuration,
        AdminMutationGuard $mutationGuard,
        MerchantDropoffEndpoint $dropoff,
        MerchantOrderPanel $orderPanel,
        ShipmentRepository $shipments,
        WarehouseRepository $warehouses,
        ?PickupSelectionService $pickupSelection = null,
        ?PickupBatchService $pickupBatch = null,
        ?CourierPickupLocalIdentityReader $pickupIdentities = null,
        ?OrderPaymentSaveHandler $orderPaymentSave = null
    ) {
        $this->actionScheduler        = $actionScheduler;
        $this->shipmentInputs         = $shipmentInputs;
        $this->shipmentExecution      = $shipmentExecution;
        $this->shipmentCreateEnqueuer = $shipmentCreateEnqueuer;
        $this->shipmentActions        = $shipmentActions;
        $this->documents              = $documents;
        $this->shipmentStatuses       = $shipmentStatuses;
        $this->courierPickups         = $courierPickups;
        $this->courierPickupHistory   = $courierPickupHistory;
        $this->warehouseSync          = $warehouseSync;
        $this->warehouseManager       = $warehouseManager;
        $this->placePlans             = $placePlans;
        $this->warehouseSetup         = $warehouseSetup;
        $this->configuration          = $configuration;
        $this->mutationGuard          = $mutationGuard;
        $this->dropoff                = $dropoff;
        $this->orderPanel             = $orderPanel;
        $this->shipments              = $shipments;
        $this->warehouses             = $warehouses;
        $this->pickupSelection        = $pickupSelection;
        $this->pickupBatch            = $pickupBatch;
        $this->pickupIdentities       = $pickupIdentities;
        $this->orderPaymentSave       = $orderPaymentSave;
    }

    public function orderPaymentSave(): ?OrderPaymentSaveHandler
    {
        return $this->orderPaymentSave;
    }

    public function actionScheduler(): ActionSchedulerRuntime
    {
        return $this->actionScheduler;
    }
    public function shipmentInputs(): ShipmentInputRuntime
    {
        return $this->shipmentInputs;
    }
    public function shipmentExecution(): ShipmentExecutionRuntime
    {
        return $this->shipmentExecution;
    }
    public function shipmentCreateEnqueuer(): ActionSchedulerShipmentCreateEnqueuer
    {
        return $this->shipmentCreateEnqueuer;
    }
    public function shipmentActions(): ShipmentActionController
    {
        return $this->shipmentActions;
    }
    public function documents(): DocumentRuntime
    {
        return $this->documents;
    }
    public function shipmentStatuses(): ShipmentStatusRuntime
    {
        return $this->shipmentStatuses;
    }
    public function courierPickups(): CourierPickupLifecycle
    {
        return $this->courierPickups;
    }
    public function courierPickupHistory(): CourierPickupHistoryRepository
    {
        return $this->courierPickupHistory;
    }
    public function warehouseSync(): SyncWarehouses
    {
        return $this->warehouseSync;
    }
    public function warehouseManager(): ManageWarehouse
    {
        return $this->warehouseManager;
    }
    public function placePlans(): MerchantPlacePlanRuntime
    {
        return $this->placePlans;
    }
    public function warehouseSetup(): WarehouseSetupController
    {
        return $this->warehouseSetup;
    }
    public function configuration(): ShipmentRuntimeConfiguration
    {
        return $this->configuration;
    }
    public function mutationGuard(): AdminMutationGuard
    {
        return $this->mutationGuard;
    }
    public function dropoff(): MerchantDropoffEndpoint
    {
        return $this->dropoff;
    }
    public function orderPanel(): MerchantOrderPanel
    {
        return $this->orderPanel;
    }
    public function shipments(): ShipmentRepository
    {
        return $this->shipments;
    }
    public function warehouses(): WarehouseRepository
    {
        return $this->warehouses;
    }
    public function pickupSelection(): ?PickupSelectionService
    {
        return $this->pickupSelection;
    }
    public function pickupBatch(): ?PickupBatchService
    {
        return $this->pickupBatch;
    }
    public function pickupIdentities(): ?CourierPickupLocalIdentityReader
    {
        return $this->pickupIdentities;
    }
}
