<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Composition\Merchant\Runtime;

use DateInterval;
use InvalidArgumentException;
use RuntimeException;
use Yandex\Delivery\WooCommerce\Admin\Security\AdminMutationGuard;
use Yandex\Delivery\WooCommerce\Admin\Shipment\PlacePlan\PlacePlanEditor;
use Yandex\Delivery\WooCommerce\Admin\Shipment\Panel\ShipmentPanel;
use Yandex\Delivery\WooCommerce\Admin\Shipment\Workspace\OrderDeliveryWorkspaceReader;
use Yandex\Delivery\WooCommerce\Admin\Warehouse\Dropoff\Endpoint\MerchantDropoffEndpoint;
use Yandex\Delivery\WooCommerce\Admin\Shipment\Actions\ShipmentActionController;
use Yandex\Delivery\WooCommerce\Application\CourierPickup\Lifecycle\CourierPickupLifecycle;
use Yandex\Delivery\WooCommerce\Application\CourierPickup\Batch\PickupBatchService;
use Yandex\Delivery\WooCommerce\Application\CourierPickup\Selection\PickupCandidateTokenCodec;
use Yandex\Delivery\WooCommerce\Application\CourierPickup\Selection\PickupSelectionService;
use Yandex\Delivery\WooCommerce\Application\CourierPickup\Selection\RepositoryWarehouseActivityResolver;
use Yandex\Delivery\WooCommerce\Application\Document\DocumentJobProcessor;
use Yandex\Delivery\WooCommerce\Application\Document\Runtime\DocumentRuntime;
use Yandex\Delivery\WooCommerce\Application\Shipment\Cancel\CancelShipment;
use Yandex\Delivery\WooCommerce\Application\Shipment\Concurrency\ShipmentLock;
use Yandex\Delivery\WooCommerce\Checkout\Policy\PaymentMethodMapping;
use Yandex\Delivery\WooCommerce\Admin\Settings\SettingsSchema;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Shipping\CheckoutInstanceSettingsReader;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Email\ShipmentTrackingNotifications;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Concurrency\WpAdvisoryLock;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Shipment\Handoff\OrderPaymentSaveHandler;
use Yandex\Delivery\WooCommerce\Domain\Policy\PaymentDecision;
use Yandex\Delivery\WooCommerce\Application\Shipment\PlacePlan\MerchantPlacePlanRuntime;
use Yandex\Delivery\WooCommerce\Application\Shipment\PlacePlan\ShipmentPlacePlanResolver;
use Yandex\Delivery\WooCommerce\Application\Warehouse\Sync\SyncWarehouses;
use Yandex\Delivery\WooCommerce\Application\Warehouse\Manage\ManageWarehouse;
use Yandex\Delivery\WooCommerce\Application\Warehouse\Dropoff\MerchantDropoffAssignment;
use Yandex\Delivery\WooCommerce\Application\Warehouse\Dropoff\MerchantDropoffReadiness;
use Yandex\Delivery\WooCommerce\Application\Warehouse\Dropoff\MerchantDropoffSearch;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\Shipment\Execution\WordPressShipmentDeliveryApiProvider;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\ShipmentKey;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Order\Status\WordPressWooCommerceOrderStatusGateway;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Shipment\Handoff\ShipmentInputRuntime;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\ActionScheduler\CourierPickup\{
    ActionSchedulerCourierPickupContinuationScheduler
};
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\ActionScheduler\Core\ActionSchedulerScheduler;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\ActionScheduler\Core\WordPressActionSchedulerClient;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\ActionScheduler\Core\WordPressOneOffActionRegistry;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\ActionScheduler\Document\ActionSchedulerDocumentJobQueue;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\ActionScheduler\ShipmentCreate\{
    ActionSchedulerShipmentCreateEnqueuer
};
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\ActionScheduler\ShipmentManual\{
    ActionSchedulerManualShipmentCreator
};
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\ActionScheduler\ShipmentStatus\ShipmentStatusRuntime;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Composition\Admin\WarehouseSetupControllerFactory;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Concurrency\WpLock;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\CourierPickup\WpdbCourierPickupRepository;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\CourierPickup\WpdbP65CourierPickupCandidateReader;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\CourierPickup\WpdbPickupMembershipReader;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\Document\WpdbDocumentJobStore;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\PlacePlan\WpdbPlacePlanRepository;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\Shipment\Cancellation\WpdbShipmentCancellationStore;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\Shipment\Input\WpdbShipmentInputStore;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\Shipment\Status\WpdbShipmentStatusPollingStore;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\TableNames;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\Warehouse\DatabaseWarehouseRepository;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\Warehouse\WordPressWarehouseSiteId;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\WpdbShipmentRepository;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\Document\DocumentContentGeneratorAdapter;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\Shipment\Cancellation\{
    DeliveryApiShipmentCancellationGateway
};
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\Shipment\Execution\ShipmentExecutionRuntimeFactory;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\Shipment\Status\WpHttpShipmentHistoryGateway;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\Shipment\Status\WpHttpShipmentInfoGateway;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\SystemClock;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Logging\WooCommerceErrorLogger;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Settings\ShipmentRuntime\{
    WordPressShipmentRuntimeConfigurationAdapter
};
use Yandex\Delivery\WooCommerce\Module\Runtime\ActionSchedulerRuntime;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Settings\HandoffSettings;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Settings\WarehouseSyncSettings;
use Yandex\Delivery\WooCommerce\Scheduling\ActionSchedulerLifecycle;
use Yandex\Delivery\WooCommerce\Scheduling\ActionSchedulerRegistry;
use Yandex\Delivery\WooCommerce\Scheduling\RecurringAction;

/** Sole raw-construction owner for the merchant runtime graph. */
final class MerchantRuntimeBundleFactory
{
    /** @var array<string,MerchantRuntimeBundle> */ private static $shared = [];

    private function __construct()
    {
    }

    public static function createForWordPress(): MerchantRuntimeBundle
    {
        global $wpdb;
        if (! $wpdb instanceof \wpdb || ! is_string($wpdb->prefix) || '' === $wpdb->prefix) {
            throw new InvalidArgumentException('A valid WordPress database connection is required.');
        }

        $logger              = new WooCommerceErrorLogger();
        $siteId              = WordPressWarehouseSiteId::resolve($wpdb);
        $schedulerSiteId     = self::schedulerSiteId($siteId);
        $tables              = new TableNames($wpdb->prefix);
        $configuration       = (new WordPressShipmentRuntimeConfigurationAdapter())->load();
        $shipmentComposition = ShipmentExecutionRuntimeFactory::createForWordPress($configuration, $logger);
        $inputs              = $shipmentComposition->inputs();
        $execution           = $shipmentComposition->execution();
        $deliveryApi         = $shipmentComposition->deliveryApi();
        $documentApi         = $shipmentComposition->documentApi();
        $courierPickupApi    = $shipmentComposition->courierPickupApi();
        $warehouseApi        = $shipmentComposition->warehouseApi();
        $pickupPointApi      = $shipmentComposition->pickupPointApi();

        $day = defined('DAY_IN_SECONDS') ? (int) constant('DAY_IN_SECONDS') : 86400;
        $registry = new ActionSchedulerRegistry(
            'yandex-delivery-woocommerce',
            [
                new RecurringAction(
                    'yandex_delivery_woocommerce_warehouse_sync',
                    3600,
                    [],
                    (new WarehouseSyncSettings())->enabled(),
                ),
                new RecurringAction('yandex_delivery_woocommerce_document_cleanup', $day),
                new RecurringAction('yandex_delivery_woocommerce_merchant_recovery', 300),
            ],
        );
        $client                 = new WordPressActionSchedulerClient();
        $oneOffs                = new WordPressOneOffActionRegistry($wpdb, $schedulerSiteId);
        $scheduler              = new ActionSchedulerScheduler($registry, $client, $oneOffs);
        $lifecycle              = new ActionSchedulerLifecycle($registry, $client, $oneOffs);
        $actionScheduler        = new ActionSchedulerRuntime($lifecycle);
        $shipmentCreateEnqueuer = new ActionSchedulerShipmentCreateEnqueuer(
            $configuration->createTrigger(),
            $scheduler,
        );
        $shipments              = new WpdbShipmentRepository($wpdb, $tables, $siteId);
        $statusStore            = new WpdbShipmentStatusPollingStore($wpdb, $tables);
        $statusRuntime          = new ShipmentStatusRuntime(
            $statusStore,
            new WpHttpShipmentHistoryGateway($shipments, $deliveryApi, $logger),
            new WpHttpShipmentInfoGateway($shipments, $deliveryApi, $logger),
            new WordPressWooCommerceOrderStatusGateway(),
            $configuration,
            $scheduler,
            $siteId,
            $logger,
            new ShipmentTrackingNotifications($statusStore, $scheduler, new WpAdvisoryLock(), $siteId, $logger),
        );
        $cancellationStore      = new WpdbShipmentCancellationStore($wpdb, $tables);
        $canceller              = new CancelShipment(
            new DeliveryApiShipmentCancellationGateway($shipments, $deliveryApi),
            $cancellationStore,
            $logger,
        );
        $manualCreator          = new ActionSchedulerManualShipmentCreator(
            $inputs,
            $scheduler,
            self::operatorRequestIdentity(new WpdbShipmentInputStore($wpdb, $tables), $siteId),
            null,
            [ $inputs, 'prepareShipment' ],
        );
        $guard                  = new AdminMutationGuard();
        $shipmentActions        = new ShipmentActionController(
            $guard,
            $statusStore,
            $statusRuntime->poller(),
            $manualCreator,
            $canceller,
            $cancellationStore,
            $shipments,
            null,
            $logger,
        );
        $documentStore          = new WpdbDocumentJobStore($wpdb, $tables->documentJobs(), self::siteIdentity($siteId));
        $documents              = new DocumentRuntime(
            $documentStore,
            new DocumentJobProcessor(
                $documentStore,
                new DocumentContentGeneratorAdapter($documentApi),
                $configuration->documentRetentionDays(),
            ),
            new ActionSchedulerDocumentJobQueue($scheduler),
            $configuration->documentMaxAttempts(),
            $configuration->documentRetryDelaySeconds(),
        );
        $courierPickupHistory   = new WpdbCourierPickupRepository($wpdb, $tables, $siteId);
        $courierPickups         = new CourierPickupLifecycle(
            $courierPickupHistory,
            $courierPickupApi,
            new SystemClock(),
            new DateInterval('PT5M'),
            new ActionSchedulerCourierPickupContinuationScheduler($scheduler),
        );
        $warehouses             = new DatabaseWarehouseRepository(
            $wpdb,
            $tables->warehouses(),
            $siteId,
            new WpLock(),
            null,
            $tables->warehouseProvisioning(),
        );
        $warehouseSync          = new SyncWarehouses($warehouseApi, $warehouses);
        $warehouseManager       = new ManageWarehouse($warehouses);
        $placePlanRepository    = new WpdbPlacePlanRepository($wpdb, $tables->placePlans());
        $placePlans             = new MerchantPlacePlanRuntime(
            $inputs,
            new PlacePlanEditor($placePlanRepository),
            new ShipmentPlacePlanResolver($placePlanRepository),
        );
        $warehouseSetup         = WarehouseSetupControllerFactory::createForWordPress($logger);
        $dropoffAssignment      = new MerchantDropoffAssignment($pickupPointApi, $warehouses);
        $dropoff                = new MerchantDropoffEndpoint(
            new MerchantDropoffSearch($pickupPointApi),
            $dropoffAssignment,
            new MerchantDropoffReadiness($pickupPointApi, $warehouses, $dropoffAssignment),
            new WordPressShipmentDeliveryApiProvider($logger),
        );
        $pickupSelection = new PickupSelectionService(
            new WpdbP65CourierPickupCandidateReader($wpdb, $tables),
            new RepositoryWarehouseActivityResolver(
                $warehouses,
                static function () use ($siteId): string {
                    return $siteId;
                },
            ),
            $inputs,
            new PickupCandidateTokenCodec(
                hash('sha256', (string) wp_salt('auth')),
                new SystemClock(),
            ),
        );
        $pickupBatch = new PickupBatchService(
            $pickupSelection,
            $courierPickupHistory,
            $courierPickups,
        );
        $orderPanel             = new MerchantOrderPanel(
            $shipments,
            new ShipmentPanel(),
            $statusStore,
            $siteId,
            $cancellationStore,
            null,
            $placePlans,
            null,
            new WpdbPickupMembershipReader($wpdb, $tables),
            null,
            new OrderDeliveryWorkspaceReader($warehouses, [new HandoffSettings(), 'migratedPointId']),
            $execution,
        );
        $orderPaymentSave = new OrderPaymentSaveHandler(
            static function (\WC_Order $order) use ($inputs, $shipments): bool {
                $stored = get_option(SettingsSchema::OPTION_NAME, []);
                $mapping = new PaymentMethodMapping($stored['payment_methods'] ?? []);
                $settings = new CheckoutInstanceSettingsReader();

                return $inputs->synchronizeOrderPayment(
                    $order,
                    static function (string $gateway, string $instanceId) use ($mapping, $settings): PaymentDecision {
                        return $mapping->decide($gateway, $settings->read($instanceId));
                    },
                    $shipments,
                    new ShipmentLock(new WpLock(), 300),
                );
            },
            $logger,
        );

        return new MerchantRuntimeBundle(
            $actionScheduler,
            $inputs,
            $execution,
            $shipmentCreateEnqueuer,
            $shipmentActions,
            $documents,
            $statusRuntime,
            $courierPickups,
            $courierPickupHistory,
            $warehouseSync,
            $warehouseManager,
            $placePlans,
            $warehouseSetup,
            $configuration,
            $guard,
            $dropoff,
            $orderPanel,
            $shipments,
            $warehouses,
            $pickupSelection,
            $pickupBatch,
            $courierPickupHistory,
            $orderPaymentSave,
        );
    }

    /** One runtime graph per current wpdb/site pair for cross-module composition. */
    public static function sharedForWordPress(): MerchantRuntimeBundle
    {
        global $wpdb;
        if (! $wpdb instanceof \wpdb || ! is_string($wpdb->prefix) || '' === $wpdb->prefix) {
            throw new InvalidArgumentException('A valid WordPress database connection is required.');
        }

        $key = spl_object_hash($wpdb) . ':' . WordPressWarehouseSiteId::resolve($wpdb) . ':' . $wpdb->prefix;
        if (! isset(self::$shared[ $key ])) {
            self::$shared[ $key ] = self::createForWordPress();
        }

        return self::$shared[ $key ];
    }

    private static function schedulerSiteId(string $siteId): int
    {
        $tooLong = strlen($siteId) > strlen((string) PHP_INT_MAX);
        $sameLengthOverflow = strlen($siteId) === strlen((string) PHP_INT_MAX)
            && strcmp($siteId, (string) PHP_INT_MAX) > 0;
        if (! preg_match('/^[1-9][0-9]*$/D', $siteId) || $tooLong || $sameLengthOverflow) {
            throw new RuntimeException('The WordPress site ID is not a lossless positive scheduler integer.');
        }
        $integer = (int) $siteId;
        if ($integer <= 0 || (string) $integer !== $siteId) {
            throw new RuntimeException('The WordPress site ID is not a lossless positive scheduler integer.');
        }
        return $integer;
    }

    /** @return callable(string):string */
    private static function operatorRequestIdentity(WpdbShipmentInputStore $inputs, string $siteId): callable
    {
        return static function (string $shipmentKey) use ($inputs, $siteId): string {
            $record = $inputs->find(self::shipmentKey($shipmentKey, $siteId));
            if (null === $record) {
                throw new RuntimeException('Persisted shipment input is unavailable.');
            }
            return $record->getOperatorRequestId();
        };
    }

    private static function shipmentKey(string $shipmentKey, string $siteId): ShipmentKey
    {
        $key = ShipmentKey::fromKey($shipmentKey);
        if (! hash_equals($siteId, $key->getSiteId())) {
            throw new RuntimeException('Shipment identity is invalid.');
        }

        return $key;
    }

    /** @return callable():string */
    private static function siteIdentity(string $siteId): callable
    {
        return static function () use ($siteId): string {
            return $siteId;
        };
    }
}
