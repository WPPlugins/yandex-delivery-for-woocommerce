<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Composition\Merchant;

use DateTimeImmutable;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use Yandex\Delivery\WooCommerce\Admin\Onboarding\Warehouse\WarehouseSetupController;
use Yandex\Delivery\WooCommerce\Admin\Security\AdminMutationGuard;
use Yandex\Delivery\WooCommerce\Admin\Security\AdminNonceSanitizer;
use Yandex\Delivery\WooCommerce\Admin\Shipment\Actions\ShipmentActionController;
use Yandex\Delivery\WooCommerce\Admin\Warehouse\Dropoff\Endpoint\MerchantDropoffEndpoint;
use Yandex\Delivery\WooCommerce\Admin\Warehouse\Form\WarehouseForm;
use Yandex\Delivery\WooCommerce\Admin\Shipment\Actions\ShipmentActionAvailability;
use Yandex\Delivery\WooCommerce\Admin\Shipment\Actions\ShipmentActionResult;
use Yandex\Delivery\WooCommerce\Application\Document\Runtime\DocumentRequestV1;
use Yandex\Delivery\WooCommerce\Application\Document\Runtime\DocumentRuntime;
use Yandex\Delivery\WooCommerce\Application\Document\Runtime\DocumentRuntimeResult;
use Yandex\Delivery\WooCommerce\Application\CourierPickup\Lifecycle\CourierPickupLifecycle;
use Yandex\Delivery\WooCommerce\Application\CourierPickup\Lifecycle\CourierPickupSlotUnavailable;
use Yandex\Delivery\WooCommerce\Application\CourierPickup\Batch\PickupBatchService;
use Yandex\Delivery\WooCommerce\Application\CourierPickup\Batch\PickupBatchCreateFailed;
use Yandex\Delivery\WooCommerce\Application\CourierPickup\Selection\PickupSelectionFailure;
use Yandex\Delivery\WooCommerce\Application\Selection\SelectionException;
use Yandex\Delivery\WooCommerce\Checkout\Package\Snapshot\ResolvedPackageSnapshotCodec;
use Yandex\Delivery\WooCommerce\Domain\Dto\DeliveryDestination;
use Yandex\Delivery\WooCommerce\Application\Shipment\Concurrency\ShipmentLock;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Concurrency\WpLock;
use Yandex\Delivery\WooCommerce\Application\Shipment\Confirm\ConfirmationRejected;
use Yandex\Delivery\WooCommerce\Application\Shipment\PlacePlan\MerchantPlacePlanRuntime;
use Yandex\Delivery\WooCommerce\Application\Shipment\Runtime\ShipmentRuntimeConfiguration;
use Yandex\Delivery\WooCommerce\Application\Warehouse\Manage\ManageWarehouse;
use Yandex\Delivery\WooCommerce\Application\Warehouse\Sync\SyncWarehouses;
use Yandex\Delivery\WooCommerce\Domain\Dto\CourierPickup\CreatePickupRequest;
use Yandex\Delivery\WooCommerce\Domain\Dto\Document\HandoverActRequest;
use Yandex\Delivery\WooCommerce\Application\Warehouse\Manage\WarehouseManagementException;
use Yandex\Delivery\WooCommerce\Domain\Dto\Document\LabelDocumentRequest;
use Yandex\Delivery\WooCommerce\Domain\Model\CourierPickup;
use Yandex\Delivery\WooCommerce\Domain\Model\CourierPickupState;
use Yandex\Delivery\WooCommerce\Domain\Model\PlacePlan;
use Yandex\Delivery\WooCommerce\Domain\Model\Shipment;
use Yandex\Delivery\WooCommerce\Domain\Model\Warehouse;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\ShipmentKey;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\ActionScheduler\ShipmentCreate\{
    ActionSchedulerShipmentCreateEnqueuer
};
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\ActionScheduler\ShipmentStatus\ShipmentStatusRuntime;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\ActionScheduler\ShipmentStatus\ShipmentStatusRuntimeResult;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Composition\Merchant\Runtime\MerchantRuntimeBundle;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Composition\Merchant\Runtime\MerchantOrderPanel;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Shipment\Handoff\ShipmentInputRuntime;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Shipment\Handoff\ShipmentInputException;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Email\ShipmentTrackingNotifications;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\Shipment\Execution\ShipmentExecutionRuntime;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\Shipment\Execution\ShipmentExecutionRuntimeResult;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Logging\ShipmentFailureLog;
use Yandex\Delivery\WooCommerce\Ports\DeliveryApiErrorException;
use Yandex\Delivery\WooCommerce\Ports\DeliveryApiHttpException;
use Yandex\Delivery\WooCommerce\Ports\DeliveryApiTransportException;
use Yandex\Delivery\WooCommerce\Ports\ErrorLogger;
use Yandex\Delivery\WooCommerce\Ports\ShipmentRepository;
use Yandex\Delivery\WooCommerce\Ports\WarehouseRepository;
use Yandex\Delivery\WooCommerce\Ports\CourierPickupLocalIdentityReader;
use Yandex\Delivery\WooCommerce\Scheduling\ActionSchedulerRegistry;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Settings\WarehouseSyncSettings;
use Yandex\Delivery\WooCommerce\Security\Input\PlainTextIdentifier;
use Yandex\Delivery\WooCommerce\Security\Input\PositiveInteger;

/** Thin WordPress transport over explicit merchant capabilities. */
final class MerchantRegistrar
{
    public const REST_NAMESPACE         = 'yandex-delivery/v1';
    public const CAPABILITY             = 'manage_woocommerce';
    public const WAREHOUSE_NONCE_ACTION = 'yandex_delivery_warehouse';
    public const COURIER_NONCE_ACTION   = 'yandex_delivery_courier_pickup';
    public const DOCUMENT_NONCE_ACTION  = 'yandex_delivery_document';
    private const ORDER_PICKUP = 'yandex_delivery_order_pickup';
    public const PLACES_NONCE_ACTION    = 'yandex_delivery_places';

    private const SCRIPT_HANDLE = 'yandex-delivery-merchant';

    private const PICKUP_LOG_OPERATIONS = [
        'search'      => 'order_pickup_search',
        'preview'     => 'order_pickup_preview',
        'recalculate' => 'order_pickup_recalculate',
        'save'        => 'order_pickup_confirm',
    ];

    /** @var ShipmentRuntimeConfiguration */ private $configuration;
    /** @var ShipmentInputRuntime */ private $shipmentInputs;
    /** @var MerchantOrderPanel */ private $orderPanel;
    /** @var ShipmentRepository */ private $shipments;
    /** @var WarehouseRepository */ private $warehouses;
    /** @var ActionSchedulerShipmentCreateEnqueuer */ private $shipmentCreateEnqueuer;
    /** @var SyncWarehouses */ private $warehouseSync;
    /** @var ManageWarehouse */ private $warehouseManager;
    /** @var WarehouseSetupController */ private $warehouseSetup;
    /** @var CourierPickupLifecycle */ private $courierPickups;
    /** @var PickupBatchService|null */ private $pickupBatch;
    /** @var CourierPickupLocalIdentityReader|null */ private $pickupIdentities;
    /** @var DocumentRuntime */ private $documents;
    /** @var MerchantPlacePlanRuntime */ private $placePlans;
    /** @var ShipmentExecutionRuntime */ private $shipmentExecution;
    /** @var ShipmentStatusRuntime */ private $shipmentStatuses;
    /** @var ShipmentActionController */ private $shipmentActions;
    /** @var MerchantDropoffEndpoint */ private $dropoff;
    /** @var AdminMutationGuard */ private $mutationGuard;
    /** @var ErrorLogger|null */ private $logger;
    /** @var bool */ private $registered       = false;
    /** @var bool */ private $routesRegistered = false;
    /** @var bool */ private $assetsEnqueued   = false;
    /** @var \Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Shipment\Handoff\OrderPaymentSaveHandler|null */
    private $orderPaymentSave;

    public function __construct(MerchantRuntimeBundle $bundle, ?ErrorLogger $logger = null)
    {
        $this->configuration = $bundle->configuration();
        $this->shipmentInputs = $bundle->shipmentInputs();
        $this->orderPanel = $bundle->orderPanel();
        $this->shipments = $bundle->shipments();
        $this->warehouses = $bundle->warehouses();
        $this->shipmentCreateEnqueuer = $bundle->shipmentCreateEnqueuer();
        $this->warehouseSync = $bundle->warehouseSync();
        $this->warehouseManager = $bundle->warehouseManager();
        $this->warehouseSetup = $bundle->warehouseSetup();
        $this->courierPickups = $bundle->courierPickups();
        $this->pickupBatch = $bundle->pickupBatch();
        $this->pickupIdentities = $bundle->pickupIdentities();
        $this->documents = $bundle->documents();
        $this->placePlans = $bundle->placePlans();
        $this->shipmentExecution = $bundle->shipmentExecution();
        $this->shipmentStatuses = $bundle->shipmentStatuses();
        $this->shipmentActions = $bundle->shipmentActions();
        $this->dropoff = $bundle->dropoff();
        $this->mutationGuard = $bundle->mutationGuard();
        $this->logger = $logger;
        $this->orderPaymentSave = $bundle->orderPaymentSave();
    }

    public function register(): void
    {
        if ($this->registered) {
            return;
        }

        if (null !== $this->orderPaymentSave) {
            $this->orderPaymentSave->register();
        }
        $this->shipmentStatuses->registerNotifications();

        add_action('woocommerce_order_status_changed', [ $this, 'onOrderStatusChanged' ], 10, 4);
        add_action('woocommerce_payment_complete', [ $this, 'onPaymentComplete' ], 10, 1);
        add_action('add_meta_boxes_shop_order', [ $this, 'addClassicShipmentPanel' ], 10, 0);
        add_action('add_meta_boxes', [ $this, 'addHposShipmentPanel' ], 10, 2);
        add_action('admin_enqueue_scripts', [ $this, 'enqueueAssets' ], 10, 1);
        add_action('rest_api_init', [ $this, 'registerRestRoutes' ], 10, 0);
        add_action('wp_ajax_yandex_delivery_shipment_continue', [ $this, 'continueShipment' ], 10, 0);
        add_action('wp_ajax_yandex_delivery_shipment_create', [ $this, 'createShipment' ], 10, 0);
        add_action('wp_ajax_yandex_delivery_shipment_retry', [ $this, 'retryShipment' ], 10, 0);
        add_action('wp_ajax_yandex_delivery_shipment_cancel', [ $this, 'cancelShipment' ], 10, 0);
        add_action('wp_ajax_yandex_delivery_shipment_refresh', [ $this, 'refreshShipment' ], 10, 0);
        add_action('wp_ajax_yandex_delivery_warehouse', [ $this, 'manageWarehouse' ], 10, 0);
        add_action('wp_ajax_yandex_delivery_courier_pickup', [ $this, 'manageCourierPickup' ], 10, 0);
        add_action('wp_ajax_yandex_delivery_document', [ $this, 'manageDocument' ], 10, 0);
        add_action('wp_ajax_yandex_delivery_document_fetch', [ $this, 'fetchDocument' ], 10, 0);
        add_action('wp_ajax_yandex_delivery_order_pickup', [$this, 'manageOrderPickup'], 10, 0);
        add_action('wp_ajax_yandex_delivery_places', [ $this, 'managePlaces' ], 10, 0);
        add_action(ActionSchedulerRegistry::ONE_OFF_HOOK, [ $this, 'runOneOffWorker' ], 10, 3);
        add_action('yandex_delivery_woocommerce_warehouse_sync', [ $this, 'syncWarehouses' ], 10, 0);
        add_action('yandex_delivery_woocommerce_document_cleanup', [ $this, 'cleanupDocuments' ], 10, 0);
        add_action('yandex_delivery_woocommerce_merchant_recovery', [ $this, 'recoverMerchantJobs' ], 10, 0);
        $this->registered = true;
    }

    public function onOrderStatusChanged(int $orderId, string $from, string $to, \WC_Order $order): void
    {
        if (! $this->shipmentCreateEnqueuer->isTriggeredBy($to)) {
            return;
        }
        if ($this->mustWaitForPayment($order)) {
            return;
        }
        $this->enqueueAutomaticShipments($order, $to);
    }

    public function onPaymentComplete(int $orderId): void
    {
        $order = function_exists('wc_get_order') ? wc_get_order($orderId) : null;
        if (! $order instanceof \WC_Order || ! method_exists($order, 'get_status')) {
            return;
        }
        $status = (string) $order->get_status();
        if (! $this->shipmentCreateEnqueuer->isTriggeredBy($status) || $this->mustWaitForPayment($order)) {
            return;
        }
        $this->enqueueAutomaticShipments($order, $status);
    }

    private function enqueueAutomaticShipments(\WC_Order $order, string $status): void
    {
        $result = $this->shipmentInputs->prepareOrder($order);
        foreach ($result->getRejections() as $rejection) {
            $key = new ShipmentKey($this->pickupSiteId(), $order->get_id(), $rejection->getShippingItemId());
            $this->report(
                'merchant.automatic_create_rejected',
                'automatic_create',
                new ShipmentInputException($rejection->getErrorCode()),
                $key,
            );
        }
        foreach ($result->getPrepared() as $reference) {
            $key = $reference->getShipmentKey();
            if ($this->shipments->find($key) instanceof Shipment) {
                continue;
            }
            $this->shipmentCreateEnqueuer->enqueueForOrderStatus(
                $status,
                $key,
                $reference->getOperatorRequestId(),
            );
        }
    }

    private function mustWaitForPayment(\WC_Order $order): bool
    {
        if (! method_exists($order, 'get_payment_method')) {
            return false;
        }
        $gatewayId = trim((string) $order->get_payment_method());
        if ('' === $gatewayId || ! $this->configuration->requiresConfirmedPayment($gatewayId)) {
            return false;
        }

        return ! method_exists($order, 'is_paid') || ! (bool) $order->is_paid();
    }

    public function addClassicShipmentPanel(): void
    {
        $this->addShipmentPanel('shop_order');
    }

    /**
     * @param mixed $screen Screen identifier.
     * @param mixed $order Order argument supplied by WooCommerce.
     */
    public function addHposShipmentPanel($screen = null, $order = null): void
    {
        $hposScreen = function_exists('wc_get_page_screen_id')
            ? (string) wc_get_page_screen_id('shop-order')
            : 'woocommerce_page_wc-orders';
        if ($hposScreen === (string) $screen) {
            $this->addShipmentPanel($hposScreen);
        }
    }

    /** @param mixed $subject */
    public function renderShipmentPanel($subject = null): void
    {
        if (! $this->canManageMerchant()) {
            return;
        }
        $order = $this->order($subject);
        if (! $order instanceof \WC_Order) {
            return;
        }
        echo wp_kses($this->orderPanel->render($order), MerchantOrderPanel::allowedHtml());
    }

    /** @param mixed $hookSuffix */
    public function enqueueAssets($hookSuffix = null): void
    {
        if (
            $this->assetsEnqueued
            || ! $this->canManageMerchant()
            || (! $this->isOrderScreen($hookSuffix) && ! $this->isMerchantRuntimeScreen($hookSuffix))
        ) {
            return;
        }
        if (
            ! function_exists('wp_enqueue_script')
            || ! function_exists('wp_add_inline_script')
            || ! function_exists('wp_json_encode')
        ) {
            return;
        }

        wp_enqueue_script(
            self::SCRIPT_HANDLE,
            $this->assetUrl('merchant.js'),
            [ 'wp-i18n' ],
            $this->version(),
            true,
        );
        if (function_exists('wp_set_script_translations')) {
            wp_set_script_translations(
                self::SCRIPT_HANDLE,
                'yandex-delivery-for-woocommerce',
                dirname((string) constant('YDWC_PLUGIN_FILE')) . '/languages',
            );
        }
        if (function_exists('wp_enqueue_style')) {
            wp_enqueue_style(self::SCRIPT_HANDLE, $this->assetUrl('merchant.css'), [], $this->version());
        }
        $configuration = 'window.YandexDeliveryMerchant = ';
        $configuration .= wp_json_encode($this->clientConfiguration()) . ';';
        wp_add_inline_script(self::SCRIPT_HANDLE, $configuration, 'before');
        $this->assetsEnqueued = true;
    }

    public function registerRestRoutes(): void
    {
        if ($this->routesRegistered || ! function_exists('register_rest_route')) {
            return;
        }
        foreach ([ 'cities', 'search', 'resolve', 'assign', 'reset' ] as $operation) {
            register_rest_route(
                self::REST_NAMESPACE,
                '/merchant/dropoff/' . $operation,
                [
                    'methods'             => 'POST',
                    'permission_callback' => [ $this, 'canManageMerchant' ],
                    'callback'            => [ $this, 'dropoff' . ucfirst($operation) ],
                ],
            );
        }
        $this->routesRegistered = true;
    }

    /** @param mixed $request */
    public function canManageMerchant($request = null): bool
    {
        return function_exists('current_user_can') && (bool) current_user_can(self::CAPABILITY);
    }

    /**
     * @param mixed $request REST request.
     * @return mixed
     */
    public function dropoffSearch($request)
    {
        return $this->dropoffRequest('search', $request);
    }

    /**
     * @param mixed $request REST request.
     * @return mixed
     */
    public function dropoffCities($request)
    {
        return $this->dropoffRequest('cities', $request);
    }

    /**
     * @param mixed $request REST request.
     * @return mixed
     */
    public function dropoffResolve($request)
    {
        return $this->dropoffRequest('resolve', $request);
    }

    /**
     * @param mixed $request REST request.
     * @return mixed
     */
    public function dropoffAssign($request)
    {
        return $this->dropoffRequest('assign', $request);
    }

    /**
     * @param mixed $request REST request.
     * @return mixed
     */
    public function dropoffReset($request)
    {
        return $this->dropoffRequest('reset', $request);
    }

    public function createShipment(): void
    {
        $this->shipmentMutation('create');
    }

    public function continueShipment(): void
    {
        $request = $this->post();
        if (! $this->authorized('yandex_delivery_shipment_continue', $request['nonce'] ?? null)) {
            $this->failure('forbidden', 403);
            return;
        }
        try {
            $key = $this->shipmentKey($this->requiredString($request, 'shipment_key', 255));
            $version = $this->requiredInteger($request, 'version');
        } catch (Throwable $exception) {
            $this->failure('invalid_request', 400);
            return;
        }

        $now = new DateTimeImmutable('now');
        $result = $this->shipmentExecution->continueShipment($key, $version, $now);
        if (ShipmentExecutionRuntimeResult::COMPLETED === $result->getStatus()) {
            $this->shipmentStatuses->start($key->getSiteId(), $key->toKey(), (string) $key->getOrderId(), $now);
            $this->success(['reload' => true]);
            return;
        }

        $code = $result->getErrorCode();
        $reloadOn = [
            'offer_review',
            'state_conflict',
            ConfirmationRejected::BALANCE,
            ConfirmationRejected::CONTRACT,
            ConfirmationRejected::PAYMENT,
        ];
        if (in_array($code, $reloadOn, true)) {
            $this->success(['reload' => true]);
            return;
        }
        $response = ['error_code' => $code];
        if ('provider_outcome_unknown' === $code) {
            $record = $this->shipmentExecution->continuation($this->shipments->find($key));
            if (null !== $record && $record->getRowVersion() === $version + 1) {
                $response['version'] = $record->getRowVersion();
            }
        }
        $this->success($response);
    }

    public function retryShipment(): void
    {
        $this->shipmentMutation('retry');
    }

    public function cancelShipment(): void
    {
        $this->shipmentMutation('cancel');
    }

    public function refreshShipment(): void
    {
        $this->shipmentMutation('refresh');
    }

    public function manageWarehouse(): void
    {
        $request = $this->post();
        if (! $this->authorized(self::WAREHOUSE_NONCE_ACTION, $request['nonce'] ?? null)) {
            $this->failure('forbidden', 403);
            return;
        }
        try {
            $operation = $this->optionalString($request, 'operation') ?? 'status';
            if ('sync' === $operation) {
                $result = $this->warehouseSync->sync();
                $this->success(
                    [
                        'message'      => __('Warehouses synchronized.', 'yandex-delivery-for-woocommerce'),
                        'remote_count' => count($result->remoteWarehouses()),
                    ],
                );
                return;
            }
            if ('set_default' === $operation) {
                $warehouse = $this->warehouseManager->setDefault(
                    $this->requiredString($request, 'station_id'),
                );
                $this->success(
                    $this->warehouseResult(
                        $warehouse,
                        __('Default warehouse updated.', 'yandex-delivery-for-woocommerce'),
                    ),
                );
                return;
            }
            if ('delete' === $operation) {
                $this->warehouseManager->delete($this->requiredString($request, 'station_id'));
                $this->success(
                    [ 'message' => __('Local warehouse deleted.', 'yandex-delivery-for-woocommerce') ],
                );
                return;
            }
            if ('update' === $operation) {
                $stationId = $this->requiredString($request, 'station_id');
                $existing = $this->warehouses->find($stationId);
                if (! $existing instanceof Warehouse) {
                    throw WarehouseManagementException::notFound();
                }
                $values = [
                    'platform_station_id' => $stationId,
                    'name' => $this->warehouseName($request, $existing),
                    'address' => $existing->getAddress(),
                    'geo' => $existing->getGeo(),
                    'contact' => $existing->getContact(),
                    'active' => $request['active'] ?? false,
                    'is_default' => $existing->isDefault(),
                    'sort' => $request['sort'] ?? $existing->getSort(),
                    'dropoff_point_id' => $existing->getDropoffPointId(),
                ];
                $warehouse = $this->warehouseManager->update(
                    $stationId,
                    WarehouseForm::fromRequest($values, $existing),
                );
                $this->success(
                    $this->warehouseResult(
                        $warehouse,
                        __('Warehouse settings saved.', 'yandex-delivery-for-woocommerce'),
                    ),
                );
                return;
            }
            if ('status' !== $operation) {
                throw new InvalidArgumentException('Warehouse operation is invalid.');
            }
            $this->success(
                [
                    'message'   => __('Warehouse status loaded.', 'yandex-delivery-for-woocommerce'),
                    'warehouse' => $this->warehouseSetup->status(),
                ],
            );
        } catch (WarehouseManagementException $exception) {
            $this->failure($exception->getErrorCode(), 409);
        } catch (Throwable $exception) {
            $this->report('merchant.warehouse_request_failed', 'warehouse_request', $exception);
            $this->failure('warehouse_request_failed', 400);
        }
    }

    /** @param array<string, mixed> $request */
    private function warehouseName(array $request, Warehouse $existing): string
    {
        if (! array_key_exists('name', $request)) {
            return (string) $existing->getName();
        }
        if (! is_string($request['name'])) {
            throw new InvalidArgumentException('Warehouse name must be a string.');
        }

        return Warehouse::PROVENANCE_MANUAL === $existing->getProvenance()
            ? sanitize_text_field($request['name'])
            : $request['name'];
    }

    public function manageCourierPickup(): void
    {
        $request = $this->post();
        if (! $this->authorized(self::COURIER_NONCE_ACTION, $request['nonce'] ?? null)) {
            $this->failure('forbidden', 403);
            return;
        }
        $operatorRequestId = null;
        try {
            $operation = $this->optionalString($request, 'operation') ?? 'options';
            $lifecycle = $this->courierPickups;
            if (in_array($operation, [ 'options', 'call' ], true)) {
                $pickupBatch = $this->pickupBatch;
                if (! $pickupBatch instanceof PickupBatchService) {
                    throw new RuntimeException('Pickup batch runtime is unavailable.');
                }
                $tokens = $this->candidateTokens($request);
                $siteId = $this->pickupSiteId();
                $context = $this->pickupContext();
                if ('options' === $operation) {
                    $preview = $pickupBatch->preview($siteId, $context, $tokens);
                    $options = array_map(
                        static function ($option): array {
                            return [ 'date' => $option->getDate(), 'interval' => $option->getInterval() ];
                        },
                        $preview->options(),
                    );
                    $composition = $preview->composition();
                    $this->success([
                        'status' => 'options',
                        'options' => $options,
                        'shipment_count' => count($composition->members()),
                        'weight_g' => $composition->weightGrams(),
                        'volume_m3' => $composition->volumeM3(),
                    ]);
                    return;
                }
                $loadersRequired = $this->loadersRequired($request);
                $pickup = $pickupBatch->create(
                    $siteId,
                    $context,
                    $tokens,
                    $this->requiredString($request, 'date'),
                    $this->requiredString($request, 'interval'),
                    $loadersRequired,
                );
                $this->success($this->courierResult($pickup));
                return;
            }
            if (! $this->pickupIdentities instanceof CourierPickupLocalIdentityReader) {
                throw new RuntimeException('Pickup identity runtime is unavailable.');
            }
            $operatorRequestId = $this->pickupIdentities->operatorRequestIdForPickupId(
                $this->requiredInteger($request, 'pickup_id'),
            );
            if (null === $operatorRequestId) {
                $this->failure('courier_pickup_not_found', 404);
                return;
            }
            $pickup = $lifecycle->find($operatorRequestId);
            if (! $pickup instanceof CourierPickup) {
                $this->failure('courier_pickup_not_found', 404);
                return;
            }
            if ('refresh' === $operation) {
                if (
                    ! in_array(
                        $pickup->getState()->getValue(),
                        [ CourierPickupState::ACTIVE, CourierPickupState::CANCEL_SENT ],
                        true,
                    )
                ) {
                    $this->failure('courier_action_unavailable', 409);
                    return;
                }
                $this->success($this->courierResult($lifecycle->refresh($operatorRequestId)));
                return;
            }
            if ('cancel' === $operation) {
                if (
                    ! in_array(
                        $pickup->getState()->getValue(),
                        [ CourierPickupState::NEW, CourierPickupState::ACTIVE ],
                        true,
                    )
                ) {
                    $this->failure('courier_action_unavailable', 409);
                    return;
                }
                $this->success($this->courierResult($lifecycle->cancel($operatorRequestId)));
                return;
            }
            throw new InvalidArgumentException('Courier pickup operation is invalid.');
        } catch (Throwable $exception) {
            if ($exception instanceof PickupBatchCreateFailed) {
                $operatorRequestId = $exception->operatorRequestId();
                $exception = $exception->getPrevious() ?? $exception;
            }
            $this->report('merchant.courier_pickup_failed', 'courier_pickup', $exception);
            $pickup = null;
            if (is_string($operatorRequestId) && '' !== $operatorRequestId) {
                try {
                    $pickup = $this->courierPickups->find($operatorRequestId);
                } catch (Throwable $lookupException) {
                    $this->report(
                        'merchant.courier_pickup_lookup_failed',
                        'courier_pickup_lookup',
                        $lookupException,
                    );
                    $pickup = null;
                }
            }
            if (
                $pickup instanceof CourierPickup
                && in_array(
                    $pickup->getState()->getValue(),
                    [ CourierPickupState::CALL_SENT, CourierPickupState::CANCEL_SENT ],
                    true,
                )
            ) {
                $this->failure('manual_action_required', 409, $this->courierResult($pickup));
                return;
            }
            if ($exception instanceof CourierPickupSlotUnavailable) {
                $this->failure('courier_slot_unavailable', 409);
                return;
            }
            if ($exception instanceof PickupSelectionFailure) {
                $this->failure($exception->reasonCode(), 409);
                return;
            }
            if ($exception instanceof DeliveryApiErrorException) {
                $this->failure('courier_provider_rejected', 409);
                return;
            }
            if (
                $exception instanceof DeliveryApiHttpException
                || $exception instanceof DeliveryApiTransportException
            ) {
                $this->failure('courier_provider_unavailable', 503);
                return;
            }
            $this->failure('courier_request_failed', 400);
        }
    }

    public function manageDocument(): void
    {
        $request = $this->post();
        if (! $this->authorized(self::DOCUMENT_NONCE_ACTION, $request['nonce'] ?? null)) {
            $this->failure('forbidden', 403);
            return;
        }
        try {
            $operation = $this->requiredString($request, 'operation');
            $documentOperation = 'status' === $operation
                ? $this->requiredString($request, 'document_operation')
                : $operation;
            if (! in_array($documentOperation, [ 'request_labels', 'request_handover_act' ], true)) {
                $this->failure('invalid_request', 400);
                return;
            }
            $key = $this->shipmentKey($this->requiredString($request, 'shipment_key', 255));
            $shipment = $this->shipments->find($key);
            if (
                ! $shipment instanceof Shipment
                || ! $shipment->getState()->isConfirmed()
                || null === $shipment->getRequestId()
            ) {
                $this->failure('action_unavailable', 409);
                return;
            }
            $requestId = $shipment->getRequestId();
            $jobId = $this->documentJobId($key, $documentOperation, $requestId);
            $document = 'request_labels' === $documentOperation
                ? DocumentRequestV1::labels(
                    $key->getSiteId(),
                    $jobId,
                    new LabelDocumentRequest([ $requestId ], LabelDocumentRequest::GENERATE_TYPE_ONE, '210x297'),
                )
                : DocumentRequestV1::handoverAct(
                    $key->getSiteId(),
                    $jobId,
                    new HandoverActRequest([ $requestId ]),
                );
            $result = 'status' === $operation
                ? $this->documents->status($jobId)
                : $this->documents->request($document);
            $data = $this->documentResult($result);
            if ('failed' === $result->getStatus()) {
                $this->failure('document_failed', 409, $data);
                return;
            }
            if (in_array($result->getStatus(), [ 'not_ready', 'retryable_failure' ], true)) {
                $errorCode = null !== $result->getErrorCode()
                    ? $result->getErrorCode()
                    : 'document_request_failed';
                $this->failure($errorCode, 409, $data);
                return;
            }
            $this->success($data);
        } catch (Throwable $exception) {
            $this->report('merchant.document_request_failed', 'document_request', $exception);
            $this->failure('document_request_failed', 400);
        }
    }

    public function fetchDocument(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Capability and nonce authorization follows immediately.
        $request = $this->unslash($_POST);
        if (! $this->authorized(self::DOCUMENT_NONCE_ACTION, $request['nonce'] ?? null)) {
            $this->failure('forbidden', 403);
            return;
        }

        try {
            $operation = $this->requiredString($request, 'operation');
            $jobId     = $this->requiredString($request, 'job_id');
            $filename  = 'yandex-delivery-document.pdf';
            if ('download' === $operation) {
                $response = $this->documents->download($jobId, $filename);
            } elseif ('print' === $operation) {
                $response = $this->documents->print($jobId, $filename);
            } else {
                throw new InvalidArgumentException('Document fetch operation is invalid.');
            }
        } catch (Throwable $exception) {
            $this->report('merchant.document_fetch_failed', 'document_fetch', $exception);
            $this->failure('document_fetch_failed', 400);
            return;
        }

        if (function_exists('status_header')) {
            status_header($response->statusCode());
        }
        foreach ($response->headers() as $name => $value) {
            header($name . ': ' . $value);
        }
        if (200 === $response->statusCode()) {
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Validated private PDF bytes.
            echo $response->body();
        }
        exit;
    }

    public function manageOrderPickup(): void
    {
        $request = $this->post();
        $operation = null;
        $correlation = null;
        try {
            if (! $this->authorized(self::ORDER_PICKUP, $request['nonce'] ?? null)) {
                throw new ShipmentInputException('pickup_forbidden');
            }
            $id = $this->requiredInteger($request, 'order_id');
            $correlation = substr(hash('sha256', 'site:' . $this->pickupSiteId() . ':order:' . $id), 0, 32);
            if (! Runtime\OrderPickupEditor::canEdit($id)) {
                throw new ShipmentInputException('pickup_forbidden');
            }
            $order = wc_get_order($id);
            if (! $order instanceof \WC_Order || 'shop_order' !== $order->get_type()) {
                throw new InvalidArgumentException('Invalid order.');
            }
            $editor = new Runtime\OrderPickupEditor($this->shipmentInputs, $this->placePlans);
            $operation = $this->requiredString($request, 'operation');
            if ('search' === $operation) {
                $result = $editor->search($order, $this->requiredInteger($request, 'geo_id'));
            } elseif ('recalculate' === $operation) {
                $result = $editor->preview($order);
            } elseif ('preview' === $operation) {
                $result = $editor->preview($order, $this->requiredString($request, 'point_id'));
            } elseif ('save' === $operation) {
                $editor->save(
                    $order,
                    $this->requiredString($request, 'point_id'),
                    $this->requiredString($request, 'confirmation'),
                );
                $result = ['saved' => true];
            } else {
                throw new InvalidArgumentException('Invalid pickup operation.');
            }
        } catch (Throwable $failure) {
            $this->report(
                'merchant.order_pickup_failed',
                self::PICKUP_LOG_OPERATIONS[$operation] ?? 'order_pickup',
                $failure,
                null,
                $correlation,
            );
            if ($failure instanceof ShipmentInputException && 'pickup_forbidden' === $failure->getErrorCode()) {
                $this->failure('forbidden', 403);
                return;
            }
            $this->failure('order_pickup_failed', 409);
            return;
        }
        $this->success($result);
    }

    public function managePlaces(): void
    {
        $request = $this->post();
        if (! $this->authorized(self::PLACES_NONCE_ACTION, $request['nonce'] ?? null)) {
            $this->failure('forbidden', 403);
            return;
        }
        try {
            $key = $this->shipmentKey($this->requiredString($request, 'shipment_key', 255));
            $operation = $this->optionalString($request, 'operation') ?? 'load';
            if (! in_array($operation, ['save', 'load'], true)) {
                throw new InvalidArgumentException('Places operation is invalid.');
            }
            $quotedPlan = null;
            if ('save' === $operation) {
                $encodedPlaces = $request['places'] ?? null;
                if (! is_string($encodedPlaces) || 262144 < strlen($encodedPlaces)) {
                    throw new InvalidArgumentException('Places payload is invalid.');
                }
                $places = json_decode($encodedPlaces, true, 64, JSON_THROW_ON_ERROR);
                if (! is_array($places)) {
                    throw new InvalidArgumentException('Places payload is invalid.');
                }
                $lock = new ShipmentLock(new WpLock(), 300);
                if (! $lock->acquire($key)) {
                    $this->failure('claim_conflict', 409);
                    return;
                }
                try {
                    if ($this->shipments->find($key) instanceof Shipment) {
                        throw new ShipmentInputException('action_unavailable');
                    }
                    $input = $this->shipmentInputs->prepareShipment($key->toKey());
                    $payload = $input->getEvidence()->payload();
                    if (DeliveryDestination::PICKUP === $payload['destination']['type']) {
                        $quotedPlan = (new ResolvedPackageSnapshotCodec())
                            ->decode($payload['resolved'])->getPlacePlan();
                    }
                    $plan = $this->placePlans->save($key, $places);
                } finally {
                    $lock->release($key);
                }
            } else {
                $plan = $this->placePlans->load($key);
            }
            $result = $this->placePlanResult($plan);
            if (null !== $quotedPlan && null !== $plan) {
                $result['requires_requote'] = ! $quotedPlan->hasSameMeasurements($plan);
            }
            $this->success($result);
        } catch (Throwable $exception) {
            $this->report('merchant.place_plan_failed', 'place_plan', $exception, $key ?? null);
            if (
                $exception instanceof ShipmentInputException
                && in_array($exception->getErrorCode(), ['package_drift', 'action_unavailable'], true)
            ) {
                $this->failure($exception->getErrorCode(), 409);
                return;
            }
            $this->failure('places_request_failed', 400);
        }
    }

    public function runOneOffWorker(string $taskName, string $entityKey, string $correlationId): void
    {
        if (ShipmentTrackingNotifications::TASK_NAME === $taskName) {
            $this->shipmentStatuses->runTrackingNotification($entityKey, $correlationId);
            return;
        }
        if (ActionSchedulerShipmentCreateEnqueuer::CREATE_TASK === $taskName) {
            $result = $this->shipmentExecution->create($entityKey, $correlationId);
            if (ShipmentExecutionRuntimeResult::COMPLETED === $result->getStatus()) {
                $this->shipmentCreateEnqueuer->enqueueConfirmation(
                    $this->shipmentKey($entityKey),
                    $correlationId,
                );
            }
            return;
        }
        if (ActionSchedulerShipmentCreateEnqueuer::CONFIRM_TASK === $taskName) {
            $result = $this->shipmentExecution->confirm($entityKey, $correlationId);
            if (ShipmentExecutionRuntimeResult::COMPLETED === $result->getStatus()) {
                $key = $this->shipmentKey($entityKey);
                $started = $this->shipmentStatuses->start(
                    $key->getSiteId(),
                    $entityKey,
                    (string) $key->getOrderId(),
                    new DateTimeImmutable('now'),
                );
                if (! $started) {
                    throw new RuntimeException('shipment_status_start_retry_required');
                }
            }
            return;
        }
        if (ShipmentStatusRuntime::TASK_NAME === $taskName) {
            $result = $this->shipmentStatuses->run(
                $this->shipmentKey($entityKey)->getSiteId(),
                $entityKey,
                new DateTimeImmutable('now'),
            );
            $retryableResults = [ ShipmentStatusRuntimeResult::FAILED, ShipmentStatusRuntimeResult::CONFLICT ];
            if (in_array($result->getStatus(), $retryableResults, true)) {
                throw new RuntimeException('shipment_status_retry_required');
            }
            $attempt = $this->shipmentStatuses->attempt($entityKey);
            if (null !== $attempt) {
                $this->shipmentActions->reconcileCancellation($attempt);
            }
            return;
        }
        if ('document-job' === $taskName) {
            $this->documents->run($entityKey, $correlationId);
            return;
        }
        if ('courier-pickup-refresh' === $taskName) {
            $this->courierPickups->refresh($entityKey);
            return;
        }
        throw new InvalidArgumentException('Merchant worker task is unknown.');
    }

    public function syncWarehouses(): void
    {
        // Re-read opt-in even for an already queued action or an older runtime bundle.
        if (! (new WarehouseSyncSettings())->enabled()) {
            return;
        }
        $this->warehouseSync->sync();
    }

    public function cleanupDocuments(): void
    {
        $this->documents->cleanup(new DateTimeImmutable('now'));
    }

    public function recoverMerchantJobs(): void
    {
        $now    = new DateTimeImmutable('now');
        $failed = false;
        try {
            $this->shipmentStatuses->recover($now);
        } catch (Throwable $exception) {
            $this->report('merchant.recovery_failed', 'shipment_status_recovery', $exception);
            $failed = true;
        }
        try {
            $this->documents->recover($now);
        } catch (Throwable $exception) {
            $this->report('merchant.recovery_failed', 'document_recovery', $exception);
            $failed = true;
        }
        if ($failed) {
            throw new RuntimeException('merchant_recovery_retry_required');
        }
    }

    private function addShipmentPanel(string $screen): void
    {
        if ($this->canManageMerchant() && function_exists('add_meta_box')) {
            add_meta_box(
                'yandex-delivery-shipment',
                __('Yandex Delivery', 'yandex-delivery-for-woocommerce'),
                [ $this, 'renderShipmentPanel' ],
                $screen,
                'normal',
                'default',
            );
        }
    }

    /** @param mixed $subject */
    private function order($subject): ?\WC_Order
    {
        if ($subject instanceof \WC_Order) {
            return $subject;
        }
        $orderId = is_object($subject) && isset($subject->ID)
            ? (int) $subject->ID
            : (is_numeric($subject) ? (int) $subject : 0);
        $order   = 0 < $orderId && function_exists('wc_get_order') ? wc_get_order($orderId) : null;

        return $order instanceof \WC_Order ? $order : null;
    }

    /** @param mixed $hookSuffix */
    private function isOrderScreen($hookSuffix): bool
    {
        $orderScreens = [ 'post.php', 'post-new.php', 'woocommerce_page_wc-orders' ];
        if (is_string($hookSuffix) && in_array($hookSuffix, $orderScreens, true)) {
            return true;
        }
        if (! function_exists('get_current_screen')) {
            return false;
        }
        $screen = get_current_screen();

        return is_object($screen)
            && isset($screen->id)
            && in_array((string) $screen->id, [ 'shop_order', 'woocommerce_page_wc-orders' ], true);
    }

    /** @param mixed $hookSuffix */
    private function isMerchantRuntimeScreen($hookSuffix): bool
    {
        if (
            is_string($hookSuffix)
            && (
                'toplevel_page_yandex-delivery' === $hookSuffix
                || false !== strpos($hookSuffix, 'yandex-delivery-warehouses')
                || false !== strpos($hookSuffix, 'yandex-delivery-pickups')
            )
        ) {
            return true;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Page identity controls read-only assets only.
        $page = isset($_GET['page']) && is_string($_GET['page']) ? sanitize_text_field(wp_unslash($_GET['page'])) : '';

        return in_array($page, [ 'yandex-delivery', 'yandex-delivery-warehouses', 'yandex-delivery-pickups' ], true);
    }

    /** @return array<string,mixed> */
    private function clientConfiguration(): array
    {
        return [
            'schema_version' => 1,
            'ajax_url'       => function_exists('admin_url') ? admin_url('admin-ajax.php') : '/wp-admin/admin-ajax.php',
            'rest_root'      => function_exists('rest_url') ? rest_url() : '/wp-json/',
            'rest_nonce'     => $this->nonce('wp_rest'),
            'action_nonces'  => [
                'create'    => $this->nonce('yandex_delivery_shipment_create'),
                'continue'  => $this->nonce('yandex_delivery_shipment_continue'),
                'retry'     => $this->nonce('yandex_delivery_shipment_retry'),
                'cancel'    => $this->nonce('yandex_delivery_shipment_cancel'),
                'refresh'   => $this->nonce('yandex_delivery_shipment_refresh'),
                'warehouse' => $this->nonce(self::WAREHOUSE_NONCE_ACTION),
                'courier'   => $this->nonce(self::COURIER_NONCE_ACTION),
                'document'  => $this->nonce(self::DOCUMENT_NONCE_ACTION),
                'order_pickup' => $this->nonce(self::ORDER_PICKUP),
                'places'    => $this->nonce(self::PLACES_NONCE_ACTION),
            ],
            'dropoff_routes' => [
                'cities' => $this->restRoute('/merchant/dropoff/cities'),
                'search' => $this->restRoute('/merchant/dropoff/search'),
                'resolve' => $this->restRoute('/merchant/dropoff/resolve'),
                'assign' => $this->restRoute('/merchant/dropoff/assign'),
                'reset'  => $this->restRoute('/merchant/dropoff/reset'),
            ],
        ];
    }

    /**
     * @param mixed $request REST request.
     * @return mixed
     */
    private function dropoffRequest(string $operation, $request)
    {
        try {
            $values = $this->restRequestValues($request);
            $authorization = $this->mutationGuard
                ->authorizeNonce(self::WAREHOUSE_NONCE_ACTION, $values['nonce'] ?? null);
            if ($authorization->isDenied()) {
                return $this->restError('forbidden', 403);
            }
            if ('search' === $operation) {
                return $this->dropoff->search($this->requiredInteger($values, 'geo_id'));
            }
            if ('cities' === $operation) {
                return $this->dropoff->cities($this->requiredString($values, 'location'));
            }
            if ('assign' === $operation) {
                return $this->dropoff->assign(
                    $this->requiredString($values, 'station_id'),
                    $this->requiredString($values, 'pickup_point_id'),
                );
            }
            if ('resolve' === $operation) {
                return $this->dropoff->resolve(
                    $this->requiredString($values, 'pickup_point_id'),
                );
            }
            if ('reset' === $operation) {
                return $this->dropoff->reset($this->requiredString($values, 'station_id'));
            }

            throw new InvalidArgumentException('Merchant dropoff operation is invalid.');
        } catch (Throwable $exception) {
            $this->report('merchant.dropoff_request_failed', 'dropoff_request', $exception);
            return $this->restError('dropoff_request_failed', 400);
        }
    }

    private function shipmentMutation(string $operation): void
    {
        $request = $this->post();
        try {
            $key = $this->shipmentKey($this->requiredString($request, 'shipment_key', 255));
        } catch (Throwable $exception) {
            $this->failure('invalid_request', 400);
            return;
        }
        $nonce   = $request['nonce'] ?? null;
        $result  = $this->shipmentActions->{$operation}($key, $nonce, new DateTimeImmutable('now'));
        $data    = $this->shipmentActionResult($result);
        if (! $result->isAuthorized()) {
            $this->failure('forbidden', 403, $data);
            return;
        }
        if (null !== $result->getErrorCode()) {
            $this->failure($result->getErrorCode(), 409, $data);
            return;
        }
        $this->success($data);
    }

    /** @param mixed $nonce Submitted nonce. */
    private function authorized(string $nonceAction, $nonce): bool
    {
        $result = $this->mutationGuard->authorize(self::CAPABILITY, $nonceAction, $nonce);

        return $result->isAuthorized();
    }

    /** @return array<string,mixed> */
    private function post(): array
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Every mutation authorizes the returned nonce before delegation.
        return $this->unslash($_POST);
    }

    /**
     * @param mixed $request REST request.
     * @return array<string,mixed>
     */
    private function restRequestValues($request): array
    {
        if (! is_object($request) || ! is_callable([ $request, 'get_json_params' ])) {
            throw new InvalidArgumentException('Merchant request is invalid.');
        }
        $values = $request->get_json_params();
        if (! is_array($values)) {
            throw new InvalidArgumentException('Merchant request is invalid.');
        }

        return AdminNonceSanitizer::sanitizeRequest($values);
    }

    /**
     * @param array<string,mixed> $values Request values.
     * @return array<string,mixed>
     */
    private function unslash(array $values): array
    {
        if (function_exists('wp_unslash')) {
            $unslashed = wp_unslash($values);
            if (is_array($unslashed)) {
                $values = $unslashed;
            }
        }

        return AdminNonceSanitizer::sanitizeRequest($values);
    }

    /** @param array<string,mixed> $request */
    private function requiredString(array $request, string $name, int $maximumLength = 191): string
    {
        $value = $this->optionalString($request, $name, $maximumLength);
        if (null === $value) {
            throw new InvalidArgumentException('Merchant request field is required.');
        }

        return $value;
    }

    /** @param array<string,mixed> $request */
    private function optionalString(array $request, string $name, int $maximumLength = 191): ?string
    {
        if (! array_key_exists($name, $request) || null === $request[$name] || '' === $request[$name]) {
            return null;
        }
        if (! is_string($request[$name]) || ! PlainTextIdentifier::isValid($request[$name], $maximumLength)) {
            throw new InvalidArgumentException('Merchant request identifier is invalid.');
        }
        $value = trim($request[ $name ]);
        if (sanitize_text_field($value) !== $value) {
            throw new InvalidArgumentException('Merchant request identifier cannot be changed by cleanup.');
        }

        return '' === $value ? null : $value;
    }

    /** @param array<string,mixed> $request */
    private function requiredInteger(array $request, string $name): int
    {
        $value = $request[ $name ] ?? null;
        if (is_int($value)) {
            return PositiveInteger::parse($value);
        }
        if (! is_string($value) || 1 !== preg_match('/^(?:0|[1-9][0-9]*)$/D', $value)) {
            throw new InvalidArgumentException('Merchant request integer is invalid.');
        }

        return PositiveInteger::parse($value);
    }

    /** @param array<string,mixed> $request */
    private function loadersRequired(array $request): bool
    {
        if (! array_key_exists('loaders_required', $request)) {
            return false;
        }
        $value = $request['loaders_required'];
        if (in_array($value, [true, 1, '1'], true)) {
            return true;
        }
        if (in_array($value, [false, 0, '0', ''], true)) {
            return false;
        }

        throw new InvalidArgumentException('Courier loader flag is invalid.');
    }

    /**
     * @param array<string, mixed> $request
     * @return string[]
     */
    private function candidateTokens(array $request): array
    {
        $encoded = $request['candidate_tokens'] ?? null;
        if (! is_string($encoded) || 81920 < strlen($encoded)) {
            throw new InvalidArgumentException('Pickup candidate tokens are invalid.');
        }
        $tokens = json_decode($encoded, true);
        if (! is_array($tokens) || [] === $tokens || 50 < count($tokens) || array_values($tokens) !== $tokens) {
            throw new InvalidArgumentException('Pickup candidate tokens are invalid.');
        }
        foreach ($tokens as $token) {
            if (! is_string($token) || '' === $token || 2048 < strlen($token)) {
                throw new InvalidArgumentException('Pickup candidate tokens are invalid.');
            }
        }

        return $tokens;
    }

    private function pickupSiteId(): string
    {
        return function_exists('get_current_blog_id') ? (string) get_current_blog_id() : '1';
    }

    private function pickupContext(): string
    {
        $userId = function_exists('get_current_user_id') ? (int) get_current_user_id() : 0;

        return 'pickup-admin-user:' . $userId;
    }

    /** @return array<string,mixed> */
    private function courierResult(CourierPickup $pickup): array
    {
        $state = $pickup->getState()->getValue();

        return [
            'message'                => __('Courier pickup updated.', 'yandex-delivery-for-woocommerce'),
            'status'                 => strtolower($state),
            'manual_action_required' => in_array(
                $state,
                [ CourierPickupState::CALL_SENT, CourierPickupState::CANCEL_SENT ],
                true,
            ),
        ];
    }

    private function shipmentKey(string $value): ShipmentKey
    {
        $key = ShipmentKey::fromKey($value);

        if (
            function_exists('get_current_blog_id')
            && ! hash_equals((string) get_current_blog_id(), $key->getSiteId())
        ) {
            throw new InvalidArgumentException('Shipment site is invalid.');
        }

        return $key;
    }

    /** @return array<string,mixed> */
    private function shipmentActionResult(ShipmentActionResult $result): array
    {
        return [
            'performed'    => $result->wasPerformed(),
            'error_code'   => $result->getErrorCode(),
            'availability' => $this->availability($result->getAvailability()),
            'message'      => $result->wasPerformed()
                ? __('Shipment updated.', 'yandex-delivery-for-woocommerce')
                : __('Shipment was not changed.', 'yandex-delivery-for-woocommerce'),
        ];
    }

    /** @return array<string,bool>|null */
    private function availability(?ShipmentActionAvailability $availability): ?array
    {
        return null === $availability ? null : [
            'create'                 => $availability->canCreate(),
            'retry'                  => $availability->canRetry(),
            'cancel'                 => $availability->canCancel(),
            'refresh'                => $availability->canRefresh(),
            'manual_action_required' => $availability->requiresManualAction(),
        ];
    }

    /** @return array<string,mixed> */
    private function documentResult(DocumentRuntimeResult $result): array
    {
        return [
            'message'    => 'queued' === $result->getStatus()
                ? __('Document queued.', 'yandex-delivery-for-woocommerce')
                : __('Document status updated.', 'yandex-delivery-for-woocommerce'),
            'job_id'     => $result->getJobId(),
            'status'     => $result->getStatus(),
            'error_code' => $result->getErrorCode(),
        ];
    }

    /** @return array<string,mixed> */
    private function warehouseResult(Warehouse $warehouse, string $message): array
    {
        return [
            'message' => $message,
            'warehouse' => [
                'station_id' => $warehouse->getPlatformStationId(),
                'name' => $warehouse->getName(),
                'active' => $warehouse->isActive(),
                'is_default' => $warehouse->isDefault(),
                'sort' => $warehouse->getSort(),
                'provenance' => $warehouse->getProvenance(),
            ],
        ];
    }

    /** @return array<string,mixed> */
    private function placePlanResult(?PlacePlan $plan): array
    {
        return [
            'message'            => null === $plan
                ? __('No custom shipment places are saved.', 'yandex-delivery-for-woocommerce')
                : __('Shipment places saved.', 'yandex-delivery-for-woocommerce'),
            'place_count'        => null === $plan ? 0 : count($plan->getPlaces()),
            'total_weight_grams' => null === $plan ? 0 : $plan->getTotalWeightGrams(),
        ];
    }

    private function documentJobId(ShipmentKey $key, string $operation, string $requestId): string
    {
        return substr(hash('sha256', $key->toKey() . '|' . $operation . '|' . $requestId . '|210x297'), 0, 40);
    }

    /** @param array<string,mixed> $data */
    private function success(array $data): void
    {
        if (function_exists('wp_send_json_success')) {
            wp_send_json_success($data);
            return;
        }
    }

    /** @param array<string,mixed> $data */
    private function failure(string $code, int $status, array $data = []): void
    {
        $data['error_code'] = $code;
        $data['message']    = $this->errorMessage($code);
        if (function_exists('wp_send_json_error')) {
            wp_send_json_error($data, $status);
            return;
        }
    }

    /** @return mixed */
    private function restError(string $code, int $status)
    {
        if (class_exists('WP_Error')) {
            return new \WP_Error($code, $this->errorMessage($code), [ 'status' => $status ]);
        }

        return [
            'error_code' => $code,
            'message'    => $this->errorMessage($code),
            'status'     => $status,
        ];
    }

    private function errorMessage(string $code): string
    {
        switch ($code) {
            case 'forbidden':
                return __('You do not have permission to manage this delivery.', 'yandex-delivery-for-woocommerce');
            case 'action_unavailable':
                // phpcs:ignore Generic.Files.LineLength.TooLong -- Translation strings remain contiguous for extraction.
                return __('This action is not available for the current shipment state.', 'yandex-delivery-for-woocommerce');
            case 'package_drift':
                // phpcs:ignore Generic.Files.LineLength.TooLong -- Translation strings remain contiguous for extraction.
                return __('The order items, dimensions or weight have changed. Check the package before creating the shipment.', 'yandex-delivery-for-woocommerce');
            case 'handoff_rejected':
                // phpcs:ignore Generic.Files.LineLength.TooLong -- Translation strings remain contiguous for extraction.
                return __('The shipment could not be created from the current order data.', 'yandex-delivery-for-woocommerce');
            case 'claim_conflict':
                // phpcs:ignore Generic.Files.LineLength.TooLong -- Translation strings remain contiguous for extraction.
                return __('Another shipment operation is already in progress. Refresh the order and try again.', 'yandex-delivery-for-woocommerce');
            case 'cancellation_rejected':
                return __('Yandex Delivery did not accept the cancellation.', 'yandex-delivery-for-woocommerce');
            case 'manual_action_required':
                // phpcs:ignore Generic.Files.LineLength.TooLong -- Translation strings remain contiguous for extraction.
                return __('The delivery result is uncertain and must be reviewed manually.', 'yandex-delivery-for-woocommerce');
            case 'provider_failure':
                // phpcs:ignore Generic.Files.LineLength.TooLong -- Translation strings remain contiguous for extraction.
                return __('Yandex Delivery could not complete the shipment action. Try again later.', 'yandex-delivery-for-woocommerce');
            case WarehouseManagementException::WAREHOUSE_NOT_FOUND:
                return __('The pickup location could not be found.', 'yandex-delivery-for-woocommerce');
            case WarehouseManagementException::STATION_ID_MISMATCH:
                return __('The pickup location identifier cannot be changed.', 'yandex-delivery-for-woocommerce');
            case WarehouseManagementException::DEFAULT_DELETE_FORBIDDEN:
                return __(
                    'Choose another default warehouse before deleting this one.',
                    'yandex-delivery-for-woocommerce',
                );
            case WarehouseManagementException::DEFAULT_REPLACEMENT_REQUIRED:
                // phpcs:ignore Generic.Files.LineLength.TooLong -- Translation strings remain contiguous for extraction.
                return __('Choose an active replacement before changing the default warehouse.', 'yandex-delivery-for-woocommerce');
            case WarehouseManagementException::WAREHOUSE_IN_USE:
                // phpcs:ignore Generic.Files.LineLength.TooLong -- Translation strings remain contiguous for extraction.
                return __('This pickup location is used by an order or shipment and cannot be deleted.', 'yandex-delivery-for-woocommerce');
            case 'document_failed':
            case 'document_request_failed':
                return __('The document could not be prepared. Try again later.', 'yandex-delivery-for-woocommerce');
            case 'document_fetch_failed':
                // phpcs:ignore Generic.Files.LineLength.TooLong -- Translation strings remain contiguous for extraction.
                return __('The document could not be opened. Prepare it again and retry.', 'yandex-delivery-for-woocommerce');
            case 'places_request_failed':
                // phpcs:ignore Generic.Files.LineLength.TooLong -- Translation strings remain contiguous for extraction.
                return __('Shipment places could not be saved. Check the data and try again.', 'yandex-delivery-for-woocommerce');
            case 'warehouse_request_failed':
                // phpcs:ignore Generic.Files.LineLength.TooLong -- Translation strings remain contiguous for extraction.
                return __('The warehouse request could not be completed. Check the data and try again.', 'yandex-delivery-for-woocommerce');
            case 'dropoff_request_failed':
                return __('Drop-off points could not be loaded. Try again later.', 'yandex-delivery-for-woocommerce');
            case 'courier_request_failed':
                return __(
                    'Courier pickup could not be updated. Refresh the order and try again.',
                    'yandex-delivery-for-woocommerce',
                );
            case 'invalid_request':
                return __(
                    'The request is invalid. Refresh the order and try again.',
                    'yandex-delivery-for-woocommerce',
                );
            default:
                return __('The delivery request could not be completed. Try again.', 'yandex-delivery-for-woocommerce');
        }
    }

    private function assetUrl(string $file): string
    {
        return function_exists('plugins_url') && defined('YDWC_PLUGIN_FILE')
            ? plugins_url('assets/build/' . $file, YDWC_PLUGIN_FILE)
            : '/assets/build/' . $file;
    }

    private function restRoute(string $route): string
    {
        return function_exists('rest_url')
            ? rest_url(self::REST_NAMESPACE . $route)
            : '/wp-json/' . self::REST_NAMESPACE . $route;
    }

    private function nonce(string $action): string
    {
        return function_exists('wp_create_nonce') ? (string) wp_create_nonce($action) : '';
    }

    private function version(): string
    {
        $version = defined('YDWC_VERSION') ? (string) constant('YDWC_VERSION') : '1.0.0';
        if (defined('YDWC_PLUGIN_FILE')) {
            $asset    = dirname((string) constant('YDWC_PLUGIN_FILE')) . '/assets/build/merchant.js';
            $modified = is_file($asset) ? filemtime($asset) : false;
            if (false !== $modified) {
                return $version . '.' . $modified;
            }
        }

        return $version;
    }

    private function report(
        string $code,
        string $operation,
        Throwable $failure,
        ?ShipmentKey $key = null,
        ?string $correlation = null
    ): void {
        $context = [
            'failure_file' => basename($failure->getFile()),
            'failure_line' => $failure->getLine(),
        ];
        if ('merchant.order_pickup_failed' === $code) {
            if (! $failure instanceof ShipmentInputException) {
                $context['reason_code'] = $this->pickupFailureReason($failure);
            }
            if (null !== $correlation) {
                $context['correlation'] = $correlation;
            }
        }
        ShipmentFailureLog::write($this->logger, $code, $operation, $failure, $key, $context);
    }

    private function pickupFailureReason(Throwable $failure): string
    {
        if ($failure instanceof SelectionException) {
            return 'pickup_selection_failed';
        }
        if ($failure instanceof DeliveryApiErrorException) {
            return 'provider_rejected';
        }
        if ($failure instanceof DeliveryApiHttpException || $failure instanceof DeliveryApiTransportException) {
            return 'provider_unavailable';
        }

        return $failure instanceof InvalidArgumentException ? 'invalid_request' : 'unexpected_failure';
    }
}
