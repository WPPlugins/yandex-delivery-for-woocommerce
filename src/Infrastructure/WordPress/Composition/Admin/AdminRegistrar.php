<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Composition\Admin;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Admin\Connection\CandidateConnectionCheckAction;
use Yandex\Delivery\WooCommerce\Admin\Connection\CandidateWarehouseApiResolver;
use Yandex\Delivery\WooCommerce\Admin\Connection\WordPressOptionConnectionSettingsStore;
use Yandex\Delivery\WooCommerce\Admin\Onboarding\OnboardingWizard;
use Yandex\Delivery\WooCommerce\Admin\Onboarding\Warehouse\WarehouseSetupController;
use Yandex\Delivery\WooCommerce\Admin\Onboarding\Warehouse\WarehouseSetupCommand;
use Yandex\Delivery\WooCommerce\Admin\Onboarding\Warehouse\WarehouseSetupPresenter;
use Yandex\Delivery\WooCommerce\Admin\Onboarding\WordPressOptionOnboardingSettingsStore;
use Yandex\Delivery\WooCommerce\Admin\Secrets\AdminSecretField;
use Yandex\Delivery\WooCommerce\Admin\Secrets\SecretCipher;
use Yandex\Delivery\WooCommerce\Admin\Secrets\SecretStore;
use Yandex\Delivery\WooCommerce\Admin\Secrets\WordPressOptionSecretStorage;
use Yandex\Delivery\WooCommerce\Admin\Security\AdminMutationGuard;
use Yandex\Delivery\WooCommerce\Admin\Security\AdminNonceSanitizer;
use Yandex\Delivery\WooCommerce\Admin\Settings\DeliveryProfileFormCodec;
use Yandex\Delivery\WooCommerce\Admin\Settings\QuickSetupFormCodec;
use Yandex\Delivery\WooCommerce\Admin\Settings\SettingsOverview;
use Yandex\Delivery\WooCommerce\Admin\Settings\SettingsOverviewSource;
use Yandex\Delivery\WooCommerce\Admin\Settings\SettingsSchema;
use Yandex\Delivery\WooCommerce\Admin\Shipment\Registry\{
    ShipmentRegistryBatchFeedbackStore,
    ShipmentRegistryDocumentBatch,
    ShipmentRegistryPageRenderer,
    ShipmentRegistryScreen,
};
use Yandex\Delivery\WooCommerce\Admin\Warehouse\CourierPickup\{
    CourierPickupHistoryReader,
    CourierPickupPageRenderer,
    CourierPickupScreen,
};
use Yandex\Delivery\WooCommerce\Admin\Warehouse\Registry\{
    WarehouseRegistryActionController,
    WarehouseRegistryPageRenderer,
    WarehouseRegistryReader,
    WarehouseRegistryScreen,
};
use Yandex\Delivery\WooCommerce\Application\Shipment\Runtime\ShipmentRuntimeConfiguration;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\Warehouse\CreateWarehouseRequest;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Admin\Shipment\{
    WooCommerceShipmentRegistryOrderLoader,
};
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Composition\Merchant\Runtime\{
    MerchantRuntimeBundleFactory,
};
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\Shipment\Registry\{
    WpdbShipmentRegistryReader,
};
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\TableNames;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\CourierPickup\WpdbCourierPickupDetailReader;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\Warehouse\WordPressWarehouseSiteId;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Settings\ShipmentRuntime\ShipmentRuntimeSettingsCodec;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Settings\WarehouseSyncSettings;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Settings\HandoffSettings;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Settings\ShipmentRuntime\{
    WordPressShipmentRuntimeSettingsWriter,
};
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Logging\WooCommerceErrorLogger;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Shipping\YandexShippingMethod;
use Yandex\Delivery\WooCommerce\Security\Contour\ContourRegistry;
use Yandex\Delivery\WooCommerce\Security\ModuleScriptTagRewriter;
use Yandex\Delivery\WooCommerce\Security\SafeWebUrl;
use Throwable;
use Yandex\Delivery\WooCommerce\Checkout\Policy\PaymentMethodMapping;

/**
 * Thin WordPress composition: this class owns hooks and transport only.  The
 * reviewed services keep all state, capability, nonce, shipping and recovery
 * policy.  It deliberately has no provider side effect during construction or
 * registration.
 */
final class AdminRegistrar
{
    public const MERCHANT_GUIDE_RELATIVE_PATH = 'docs/merchant-guide-v0.1.0.html';

    private const REST_NAMESPACE = 'yandex-delivery/v1';
    private const CONNECTION_ACTION = 'yandex_delivery_connection_check';
    private const RUNTIME_SETTINGS_ACTION = 'yandex_delivery_runtime_settings_save';
    private const WAREHOUSE_DEFAULT_ACTION = 'yandex_delivery_warehouse_default';
    private const SCRIPT_HANDLE = 'yandex-delivery-admin-warehouse';
    private const SETTINGS_FORM_VERSION = 1;
    private const SETTINGS_FORM_QUICK_SETUP = 'quick_setup';
    private const SETTINGS_FORM_DELIVERY_PROFILE = 'delivery_profile';
    private const SETTINGS_FORM_PAYMENT_METHODS = 'payment_methods';
    private const PAYMENT_METHODS_PAGE_SLUG = 'yandex-delivery-payment-methods';
    private const QUICK_SETUP_PAGE_SLUG = 'yandex-delivery';
    private const DELIVERY_PROFILE_PAGE_SLUG = 'yandex-delivery-profile';
    private const AUTOMATION_PAGE_SLUG = 'yandex-delivery-automation';
    private const ADVANCED_PAGE_SLUG = 'yandex-delivery-advanced';

    /** @var SettingsSchema */ private $settings;
    /** @var CandidateConnectionCheckAction|object */ private $connection;
    /** @var WarehouseSetupController */ private $warehouse;
    /** @var AdminMutationGuard */ private $guard;
    /** @var SettingsOverviewSource */ private $overview;
    /** @var AdminSecretField */ private $warehouseTokenField;
    /** @var WordPressShipmentRuntimeSettingsWriter */ private $runtimeSettings;
    /** @var ShipmentRegistryScreen */ private $shipments;
    /** @var WarehouseRegistryScreen */ private $warehouseRegistry;
    /** @var CourierPickupScreen|null */ private $pickups;
    /** @var string|null */ private $merchantGuideUrl;
    /** @var bool */ private $registered = false;
    /** @var bool */ private $routesRegistered = false;
    /** @var bool */ private $assetsEnqueued = false;
    /** @var bool */ private $settingsRendered = false;
    /** @var bool */ private $shipmentsRendered = false;
    /** @var bool */ private $warehouseRegistryRendered = false;
    /** @var bool */ private $pickupsRendered = false;
    /** @var bool */ private $connectionSettingsMutationActive = false;
    /** @var bool */ private $runtimeSettingsMutationActive = false;

    /** @param CandidateConnectionCheckAction|object $connection */
    public function __construct(
        SettingsSchema $settings,
        $connection,
        WarehouseSetupController $warehouse,
        AdminMutationGuard $guard,
        SettingsOverviewSource $overview,
        AdminSecretField $warehouseTokenField,
        WordPressShipmentRuntimeSettingsWriter $runtimeSettings,
        ShipmentRegistryScreen $shipments,
        WarehouseRegistryScreen $warehouseRegistry,
        ?string $merchantGuideUrl,
        ?CourierPickupScreen $pickups = null
    ) {
        if (null !== $merchantGuideUrl && ! SafeWebUrl::isSafe($merchantGuideUrl)) {
            throw new InvalidArgumentException('Merchant guide URL is invalid.');
        }
        $this->settings   = $settings;
        $this->connection = $connection;
        $this->warehouse  = $warehouse;
        $this->guard      = $guard;
        $this->overview   = $overview;
        $this->warehouseTokenField = $warehouseTokenField;
        $this->runtimeSettings = $runtimeSettings;
        $this->shipments = $shipments;
        $this->warehouseRegistry = $warehouseRegistry;
        $this->merchantGuideUrl = $merchantGuideUrl;
        $this->pickups = $pickups;
    }

    public static function forWordPress(): self
    {
        global $wpdb;
        /** @var \wpdb $wpdb */

        $contours = ContourRegistry::createDefault();
        $merchant = MerchantRuntimeBundleFactory::sharedForWordPress();
        $guard    = $merchant->mutationGuard();
        $logger   = new WooCommerceErrorLogger();
        $secrets  = new SecretStore(new WordPressOptionSecretStorage(), SecretCipher::fromWordPress());
        $settings = new SettingsSchema($contours);
        $connection = new CandidateConnectionCheckAction(
            $secrets,
            new CandidateWarehouseApiResolver($contours, null, $logger),
            new WordPressOptionConnectionSettingsStore($settings),
            SecretStore::DELIVERY_API_TOKEN,
            $logger,
        );
        $merchantGuideUrl = self::merchantGuideUrl();
        $siteId = WordPressWarehouseSiteId::resolve($wpdb);
        $tables = new TableNames($wpdb->prefix);
        $adminPostUrl = admin_url('admin-post.php');
        $adminPageUrl = admin_url('admin.php');
        $shipmentReader = new WpdbShipmentRegistryReader(
            $wpdb,
            $tables,
            $siteId,
            new WooCommerceShipmentRegistryOrderLoader(),
        );
        $shipments = new ShipmentRegistryScreen(
            $shipmentReader,
            $merchant->shipmentActions(),
            new ShipmentRegistryPageRenderer(
                $adminPostUrl,
                static function (string $action): string {
                    return (string) wp_create_nonce($action);
                },
                new ShipmentRegistryPageUrl($adminPageUrl),
                null,
                $merchantGuideUrl,
                null,
                admin_url('admin-ajax.php'),
                self::ordersPageUrl(),
            ),
            $siteId,
            null,
            null,
            new ShipmentRegistryDocumentBatch(
                $shipmentReader,
                $merchant->documents(),
                $merchant->mutationGuard(),
                $siteId,
            ),
            new ShipmentRegistryBatchFeedbackStore($siteId),
            $logger,
        );
        $pickupHistoryReader = new CourierPickupHistoryReader($merchant->courierPickupHistory());
        $pickupHistoryPageUrl = new CourierPickupHistoryPageUrl($adminPageUrl);
        $warehouseReader = new WarehouseRegistryReader($merchant->warehouses());
        $warehouseSyncSettings = new WarehouseSyncSettings();
        $warehouseRegistry = new WarehouseRegistryScreen(
            $warehouseReader,
            new WarehouseRegistryActionController(
                $merchant->mutationGuard(),
                $merchant->warehouses(),
                $merchant->warehouseManager(),
                $merchant->warehouseSync(),
                $warehouseReader,
                $merchant->dropoff(),
                [ $warehouseSyncSettings, 'save' ],
            ),
            new WarehouseRegistryPageRenderer(
                $adminPostUrl,
                static function (string $action): string {
                    return (string) wp_create_nonce($action);
                },
                new WarehouseRegistryPageUrl($adminPageUrl),
                $merchantGuideUrl,
                $warehouseSyncSettings->enabled(),
            ),
        );
        $pickupSelection = $merchant->pickupSelection();
        $pickupDetails = new WpdbCourierPickupDetailReader($wpdb, $tables);
        $pickups = new CourierPickupScreen(
            $pickupHistoryReader,
            new CourierPickupPageRenderer($pickupHistoryPageUrl),
            null,
            null === $pickupSelection
                ? null
                : static function () use ($pickupSelection, $siteId) {
                    $userId = function_exists('get_current_user_id') ? (int) get_current_user_id() : 0;

                    return $pickupSelection->candidateReport(
                        $siteId,
                        'pickup-admin-user:' . $userId,
                    );
                },
            $pickupDetails,
            $pickupDetails,
            $siteId,
            $logger,
            static function () use ($merchant): array {
                return $merchant->warehouses()->list();
            },
        );

        return new self(
            $settings,
            $connection,
            $merchant->warehouseSetup(),
            $guard,
            WordPressSettingsOverviewSource::forWordPress($wpdb),
            new AdminSecretField($secrets, SecretStore::DELIVERY_API_TOKEN),
            new WordPressShipmentRuntimeSettingsWriter($settings),
            $shipments,
            $warehouseRegistry,
            $merchantGuideUrl,
            $pickups,
        );
    }

    public function register(): void
    {
        if ($this->registered) {
            return;
        }

        add_action('admin_init', [ $this, 'registerSettings' ]);
        add_action('admin_menu', [ $this, 'registerMenu' ]);
        add_action('admin_enqueue_scripts', [ $this, 'enqueueAssets' ]);
        add_action('rest_api_init', [ $this, 'registerRoutes' ]);
        add_action('wp_ajax_' . self::CONNECTION_ACTION, [ $this, 'connectionMutation' ]);
        add_action('wp_ajax_' . self::RUNTIME_SETTINGS_ACTION, [ $this, 'runtimeSettingsMutation' ]);
        add_action('wp_ajax_' . WarehouseSetupController::NONCE_ACTION, [ $this, 'warehouseAjaxMutation' ]);
        add_action('wp_ajax_' . self::WAREHOUSE_DEFAULT_ACTION, [ $this, 'warehouseDefaultMutation' ]);
        add_action('admin_post_' . HandoffSettings::SAVE_ACTION, [$this, 'saveHandoff']);
        add_action(
            'update_option_yandex_delivery_settings',
            [ $this, 'invalidateShippingCacheWhenProfileChanges' ],
            10,
            2,
        );
        add_action(
            'admin_post_' . ShipmentRegistryPageRenderer::POST_ACTION,
            [ $this, 'shipmentRegistryMutation' ],
        );
        add_action(
            'admin_post_' . ShipmentRegistryPageRenderer::DOCUMENT_POST_ACTION,
            [ $this, 'shipmentRegistryMutation' ],
        );
        add_action(
            'admin_post_' . WarehouseRegistryPageRenderer::POST_ACTION,
            [ $this, 'warehouseRegistryMutation' ],
        );
        add_filter('script_loader_tag', [ $this, 'moduleScriptTag' ], 10, 3);
        add_filter('option_page_capability_yandex_delivery', [ $this, 'settingsCapability' ]);
        add_filter('woocommerce_shipping_methods', [ YandexShippingMethod::class, 'register' ]);
        $this->registered = true;
    }

    /** @return void */
    public function registerSettings(): void
    {
        register_setting('yandex_delivery', 'yandex_delivery_settings', [
            'type' => 'object',
            'default' => $this->settings->defaults(),
            'sanitize_callback' => [ $this, 'normalizeSettings' ],
        ]);
    }

    /** @param mixed $capability */
    public function settingsCapability($capability = null): string
    {
        return 'manage_woocommerce';
    }

    /** @param mixed $value
     * @return array<string,mixed> */
    public function normalizeSettings($value): array
    {
        if (! is_array($value)) {
            return $this->currentSettings();
        }

        /*
         * update_option() runs the registered option sanitizer for every
         * writer, not only for options.php. The authorized runtime endpoint
         * already supplies a complete, codec-validated canonical document;
         * keep it intact while that narrowly scoped write is in progress.
         */
        if ($this->connectionSettingsMutationActive || $this->runtimeSettingsMutationActive) {
            return $this->settings->normalize($value);
        }

        if (! array_key_exists('settings_form_version', $value)) {
            return $this->currentSettings();
        }

        $current = $this->currentSettings();
        try {
            if (
                (! is_string($value['settings_form_version']) && ! is_int($value['settings_form_version']))
                || (string) $value['settings_form_version'] !== (string) self::SETTINGS_FORM_VERSION
            ) {
                throw new InvalidArgumentException('Settings form version is unsupported.');
            }

            $form = $value['settings_form'] ?? null;
            if (self::SETTINGS_FORM_QUICK_SETUP === $form) {
                $keys = [ 'settings_form_version', 'settings_form', 'quick_setup' ];
                if (
                    array_diff(array_keys($value), $keys)
                    || array_diff($keys, array_keys($value))
                    || ! is_array($value['quick_setup'])
                ) {
                    throw new InvalidArgumentException('Quick Setup form has an invalid shape.');
                }
                $updated = $current;
                $updated['delivery_profile'] = QuickSetupFormCodec::merge(
                    $current['delivery_profile'],
                    $value['quick_setup'],
                );
            } elseif (self::SETTINGS_FORM_DELIVERY_PROFILE === $form) {
                $keys = [ 'settings_form_version', 'settings_form', 'delivery_profile' ];
                if (
                    array_diff(array_keys($value), $keys)
                    || array_diff($keys, array_keys($value))
                    || ! is_array($value['delivery_profile'])
                ) {
                    throw new InvalidArgumentException('Delivery profile form has an invalid shape.');
                }
                $updated = $current;
                $updated['delivery_profile'] = DeliveryProfileFormCodec::normalize($value['delivery_profile']);
            } elseif (self::SETTINGS_FORM_PAYMENT_METHODS === $form) {
                $keys = [ 'settings_form_version', 'settings_form', 'payment_methods' ];
                if (
                    array_diff(array_keys($value), $keys)
                    || array_diff($keys, array_keys($value))
                    || ! is_array($value['payment_methods'])
                    || array_diff(array_keys(PaymentMethodMapping::defaults()), array_keys($value['payment_methods']))
                ) {
                    throw new InvalidArgumentException('Payment methods form has an invalid shape.');
                }
                $updated = $current;
                $updated['payment_methods'] = (new PaymentMethodMapping(
                    $value['payment_methods'] + $current['payment_methods'],
                ))->toArray();
            } elseif (null === $form) {
                /*
                 * A tab opened before the settings split may still submit the
                 * legacy browser-key field. Keep the verified connection owner
                 * intact and apply only its complete delivery profile.
                 */
                $keys = [ 'settings_form_version', 'global', 'delivery_profile' ];
                if (
                    array_diff(array_keys($value), $keys)
                    || array_diff($keys, array_keys($value))
                    || ! is_array($value['global'])
                    || array_keys($value['global']) !== [ 'maps_browser_key' ]
                    || ! is_array($value['delivery_profile'])
                ) {
                    throw new InvalidArgumentException('Legacy delivery profile form has an invalid shape.');
                }
                $updated = $current;
                $updated['delivery_profile'] = DeliveryProfileFormCodec::normalize($value['delivery_profile']);
            } else {
                throw new InvalidArgumentException('Settings form is unsupported.');
            }

            return $this->settings->normalize($updated);
        } catch (InvalidArgumentException | \Error $exception) {
            return $current;
        }
    }

    /** @return void */
    public function registerMenu(): void
    {
        add_menu_page(
            __('Yandex Delivery', 'yandex-delivery-for-woocommerce'),
            __('Yandex Delivery', 'yandex-delivery-for-woocommerce'),
            'manage_woocommerce',
            self::QUICK_SETUP_PAGE_SLUG,
            [ $this, 'renderPage' ],
            'dashicons-location-alt',
        );
        add_submenu_page(
            self::QUICK_SETUP_PAGE_SLUG,
            __('Yandex Delivery Quick Setup', 'yandex-delivery-for-woocommerce'),
            __('Quick Setup', 'yandex-delivery-for-woocommerce'),
            // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce registers this core administration capability.
            'manage_woocommerce',
            self::QUICK_SETUP_PAGE_SLUG,
            [ $this, 'renderPage' ],
        );
        add_submenu_page(
            self::QUICK_SETUP_PAGE_SLUG,
            __('Yandex Delivery profile', 'yandex-delivery-for-woocommerce'),
            __('Delivery profile', 'yandex-delivery-for-woocommerce'),
            // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce registers this core administration capability.
            'manage_woocommerce',
            self::DELIVERY_PROFILE_PAGE_SLUG,
            [ $this, 'renderDeliveryProfilePage' ],
        );
        add_submenu_page(
            self::QUICK_SETUP_PAGE_SLUG,
            __('Yandex Delivery payment methods', 'yandex-delivery-for-woocommerce'),
            __('Payment methods', 'yandex-delivery-for-woocommerce'),
            // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce administration capability.
            'manage_woocommerce',
            self::PAYMENT_METHODS_PAGE_SLUG,
            [ $this, 'renderPaymentMethodsPage' ],
        );
        add_submenu_page(
            self::QUICK_SETUP_PAGE_SLUG,
            __('Yandex Delivery automation', 'yandex-delivery-for-woocommerce'),
            __('Automation', 'yandex-delivery-for-woocommerce'),
            // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce registers this core administration capability.
            'manage_woocommerce',
            self::AUTOMATION_PAGE_SLUG,
            [ $this, 'renderAutomationPage' ],
        );
        add_submenu_page(
            self::QUICK_SETUP_PAGE_SLUG,
            __('Yandex Delivery advanced settings', 'yandex-delivery-for-woocommerce'),
            __('Advanced', 'yandex-delivery-for-woocommerce'),
            // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce registers this core administration capability.
            'manage_woocommerce',
            self::ADVANCED_PAGE_SLUG,
            [ $this, 'renderAdvancedPage' ],
        );
        add_submenu_page(
            self::QUICK_SETUP_PAGE_SLUG,
            __('Yandex Delivery pickup locations', 'yandex-delivery-for-woocommerce'),
            __('Pickup locations', 'yandex-delivery-for-woocommerce'),
            // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce registers this core administration capability.
            'manage_woocommerce',
            WarehouseRegistryPageRenderer::PAGE_SLUG,
            [ $this, 'renderWarehouseRegistryPage' ],
        );
        add_submenu_page(
            self::QUICK_SETUP_PAGE_SLUG,
            __('Yandex Delivery orders and shipments', 'yandex-delivery-for-woocommerce'),
            __('Orders and shipments', 'yandex-delivery-for-woocommerce'),
            // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce registers this core administration capability.
            'manage_woocommerce',
            ShipmentRegistryPageRenderer::PAGE_SLUG,
            [ $this, 'renderShipmentRegistryPage' ],
        );
        add_submenu_page(
            self::QUICK_SETUP_PAGE_SLUG,
            __('Yandex Delivery pickups', 'yandex-delivery-for-woocommerce'),
            __('Pickups', 'yandex-delivery-for-woocommerce'),
            // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce registers this core administration capability.
            'manage_woocommerce',
            CourierPickupPageRenderer::PAGE_SLUG,
            [ $this, 'renderPickupPage' ],
        );
    }

    private static function ordersPageUrl(): string
    {
        $screenId = function_exists('wc_get_page_screen_id')
            ? (string) wc_get_page_screen_id('shop-order')
            : '';

        if ('' !== $screenId && 'woocommerce_page_wc-orders' !== $screenId) {
            return admin_url('edit.php') . '?post_type=shop_order';
        }

        return admin_url('admin.php') . '?page=wc-orders';
    }

    /** @return void */
    public function enqueueAssets(): void
    {
        if ($this->assetsEnqueued || ! $this->canManage()) {
            return;
        }

        $assets = $this->adminAssets();
        $config = null === $assets ? null : $this->clientConfig($assets);
        if (null === $assets || null === $config) {
            return;
        }

        // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- versionedAssetUrl embeds a content hash in the ver query parameter.
        wp_enqueue_script(self::SCRIPT_HANDLE, $assets['adapterUrl'], [ 'wp-i18n' ], null, true);
        wp_set_script_translations(
            self::SCRIPT_HANDLE,
            'yandex-delivery-for-woocommerce',
            dirname((string) constant('YDWC_PLUGIN_FILE')) . '/languages',
        );
        // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- versionedAssetUrl embeds a content hash in the ver query parameter.
        wp_enqueue_style(self::SCRIPT_HANDLE, $assets['styleUrl'], [], null);
        wp_script_add_data(self::SCRIPT_HANDLE, 'type', 'module');
        /* The configuration precedes the adapter for the classic fallback too. */
        wp_add_inline_script(
            self::SCRIPT_HANDLE,
            'window.YandexDeliveryAdmin = ' . wp_json_encode($config) . ';',
            'before',
        );
        $this->assetsEnqueued = true;
    }

    /**
     * @param mixed $tag
     * @param mixed $handle
     * @param mixed $src
     */
    public function moduleScriptTag($tag, $handle, $src = null): string
    {
        if (! is_string($tag) || self::SCRIPT_HANDLE !== $handle || ! is_string($src) || '' === $src) {
            return is_string($tag) ? $tag : '';
        }

        $canonicalSource = $this->warehouseAdapterUrl();
        if ($src !== $canonicalSource) {
            return $tag;
        }

        return ModuleScriptTagRewriter::rewrite($tag, $canonicalSource);
    }

    private function warehouseAdapterUrl(): string
    {
        $assets = $this->adminAssets();
        return null === $assets ? '' : $assets['adapterUrl'];
    }

    /** @return void */
    public function renderPage(): void
    {
        $this->renderSettingsSurface(self::SETTINGS_FORM_QUICK_SETUP);
    }

    /** @return void */
    public function renderDeliveryProfilePage(): void
    {
        $this->renderSettingsSurface(self::SETTINGS_FORM_DELIVERY_PROFILE);
    }

    /** @return void */
    public function renderPaymentMethodsPage(): void
    {
        $this->renderSettingsSurface(self::SETTINGS_FORM_PAYMENT_METHODS);
    }

    /** @return void */
    public function renderAutomationPage(): void
    {
        $this->renderSettingsSurface(self::AUTOMATION_PAGE_SLUG);
    }

    /** @return void */
    public function renderAdvancedPage(): void
    {
        $this->renderSettingsSurface(self::ADVANCED_PAGE_SLUG);
    }

    private function renderSettingsSurface(string $surface): void
    {
        if ($this->settingsRendered || ! $this->canManage()) {
            return;
        }
        $assets = $this->adminAssets();
        if (null === $assets) {
            return;
        }

        $renderer = new SettingsPageRenderer();
        $pageUrls = $this->settingsPageUrls();
        if (self::SETTINGS_FORM_PAYMENT_METHODS === $surface) {
            $renderer->renderPaymentMethods(
                $this->currentSettings()['payment_methods'],
                $this->paymentGatewayChoices(),
                $pageUrls,
                $this->merchantGuideUrl,
            );
        } elseif (self::SETTINGS_FORM_QUICK_SETUP === $surface || self::SETTINGS_FORM_DELIVERY_PROFILE === $surface) {
            $settings = $this->currentSettings();
            try {
                $overview = $this->overview->read($settings);
            } catch (Throwable $exception) {
                $overview = new SettingsOverview(false, false, [], false, false);
            }
            if (self::SETTINGS_FORM_QUICK_SETUP === $surface) {
                $renderer->renderQuickSetup(
                    $overview,
                    $settings,
                    $this->deliveryTokenInput(),
                    self::CONNECTION_ACTION,
                    $assets['ajaxUrl'],
                    admin_url('admin.php?page=wc-settings&tab=shipping'),
                    admin_url('admin.php?page=' . WarehouseRegistryPageRenderer::PAGE_SLUG),
                    $pageUrls,
                    $this->merchantGuideUrl,
                    admin_url('admin.php?page=' . ShipmentRegistryPageRenderer::PAGE_SLUG),
                    wp_create_nonce(HandoffSettings::SAVE_ACTION),
                );
            } else {
                $renderer->renderDeliveryProfile($overview, $settings, $pageUrls, $this->merchantGuideUrl);
            }
        } else {
            $runtime = (new ShipmentRuntimeSettingsCodec())->defaults();
            $runtimeWritable = false;
            try {
                $runtime = $this->runtimeSettings->read();
                $runtimeWritable = true;
            } catch (Throwable $exception) {
                $runtimeWritable = false;
            }
            if (self::AUTOMATION_PAGE_SLUG === $surface) {
                $renderer->renderAutomation(
                    $runtime,
                    self::RUNTIME_SETTINGS_ACTION,
                    $assets['ajaxUrl'],
                    $runtimeWritable,
                    $pageUrls,
                    $this->merchantGuideUrl,
                    $this->paymentGatewayChoices(),
                );
            } elseif (self::ADVANCED_PAGE_SLUG === $surface) {
                $renderer->renderAdvanced(
                    $runtime,
                    self::RUNTIME_SETTINGS_ACTION,
                    $assets['ajaxUrl'],
                    $runtimeWritable,
                    $pageUrls,
                    $this->merchantGuideUrl,
                );
            } else {
                return;
            }
        }
        $this->settingsRendered = true;
    }

    /** @return array<string,string> */
    private function settingsPageUrls(): array
    {
        return [
            self::SETTINGS_FORM_QUICK_SETUP => admin_url('admin.php?page=' . self::QUICK_SETUP_PAGE_SLUG),
            self::SETTINGS_FORM_DELIVERY_PROFILE => admin_url(
                'admin.php?page=' . self::DELIVERY_PROFILE_PAGE_SLUG,
            ),
            self::SETTINGS_FORM_PAYMENT_METHODS => admin_url('admin.php?page=' . self::PAYMENT_METHODS_PAGE_SLUG),
            'automation' => admin_url('admin.php?page=' . self::AUTOMATION_PAGE_SLUG),
            'advanced' => admin_url('admin.php?page=' . self::ADVANCED_PAGE_SLUG),
        ];
    }

    /** @return void */
    public function renderShipmentRegistryPage(): void
    {
        if ($this->shipmentsRendered || ! $this->canManage()) {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only bounded filters do not mutate state.
        $query = AdminRegistryQuerySanitizer::shipments(wp_unslash($_GET));
        $this->shipments->render($query);
        $this->shipmentsRendered = true;
    }

    /** @return void */
    public function shipmentRegistryMutation(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Existing shipment action controller validates the operation-specific nonce before reads or writes.
        $request = AdminNonceSanitizer::sanitizeRequest(wp_unslash($_POST));
        $result = $this->shipments->mutate($request);
        $location = admin_url(
            'admin.php?page=' . ShipmentRegistryPageRenderer::PAGE_SLUG
                . '&ydwc_result=' . rawurlencode($result->noticeCode()),
        );
        if (null !== $result->feedbackToken()) {
            $location .= '&ydwc_feedback=' . rawurlencode($result->feedbackToken());
        }
        if (is_string($location) && SafeWebUrl::isSafe($location)) {
            wp_safe_redirect($location, 303);
        }
    }

    /** @return void */
    public function renderWarehouseRegistryPage(): void
    {
        if ($this->warehouseRegistryRendered || ! $this->canManage()) {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only bounded pagination does not mutate state.
        $query = AdminRegistryQuerySanitizer::warehouses(wp_unslash($_GET));
        $this->warehouseRegistry->render($query);
        $this->warehouseRegistryRendered = true;
    }

    /** @return void */
    public function saveHandoff(): void
    {
        $access = $this->guard->authorize('manage_woocommerce', HandoffSettings::SAVE_ACTION, $this->post('nonce'));
        if ($access->isDenied()) {
            wp_die(esc_html__('Access denied.', 'yandex-delivery-for-woocommerce'), '', ['response' => 403]);
            return;
        }

        try {
            $dropoff = MerchantRuntimeBundleFactory::sharedForWordPress()->dropoff();
            (new HandoffSettings())->save(
                (string) $this->post('handoff_mode'),
                $this->post('point_id'),
                [$dropoff, 'resolve'],
            );
        } catch (Throwable $exception) {
            wp_die(
                esc_html__(
                    'Could not save the handoff method. Check the selected point and try again.',
                    'yandex-delivery-for-woocommerce',
                ),
                '',
                ['back_link' => true],
            );
            return;
        }
        wp_safe_redirect(admin_url('admin.php?page=' . self::QUICK_SETUP_PAGE_SLUG . '#ydwc-settings-warehouses'), 303);
    }

    public function warehouseRegistryMutation(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WarehouseRegistryActionController owns capability and nonce authorization.
        $request = AdminNonceSanitizer::sanitizeRequest(wp_unslash($_POST));
        $notice = $this->warehouseRegistry->mutate($request);
        $location = admin_url(
            'admin.php?page=' . WarehouseRegistryPageRenderer::PAGE_SLUG
                . '&ydwc_result=' . rawurlencode($notice),
        );
        if (is_string($location) && SafeWebUrl::isSafe($location)) {
            wp_safe_redirect($location, 303);
        }
    }

    /** @return void */
    public function renderPickupPage(): void
    {
        if ($this->pickupsRendered || ! $this->canManage() || null === $this->pickups) {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only bounded filters do not mutate state.
        $query = AdminRegistryQuerySanitizer::pickups(wp_unslash($_GET));
        $this->pickups->render($query);
        $this->pickupsRendered = true;
    }

    /** @return void */
    public function registerRoutes(): void
    {
        if ($this->routesRegistered) {
            return;
        }

        register_rest_route(self::REST_NAMESPACE, '/warehouse/status', [
            'methods' => 'GET',
            'permission_callback' => [ $this, 'canManage' ],
            'callback' => [ $this, 'warehouseStatus' ],
        ]);
        register_rest_route(self::REST_NAMESPACE, '/warehouse/(?P<operation>create|import|reconcile|retry)', [
            'methods' => 'POST',
            'permission_callback' => [ $this, 'canManage' ],
            'callback' => [ $this, 'warehouseRestMutation' ],
        ]);
        $this->routesRegistered = true;
    }

    /** @param mixed $request */
    public function canManage($request = null): bool
    {
        return (bool) current_user_can('manage_woocommerce');
    }

    /** @param mixed $request
     * @return array<string,mixed> */
    public function warehouseStatus($request = null): array
    {
        return $this->warehouse->status();
    }

    /** @param object $request
     * @return array<string,mixed> */
    public function warehouseRestMutation($request): array
    {
        $params = $this->restJson($request);
        $operation = is_object($request) && is_callable([ $request, 'get_param' ])
            ? $request->get_param('operation')
            : null;
        if (null === $params || ! is_string($operation)) {
            return $this->invalidWarehouseRequest();
        }

        return $this->warehouseMutation($operation, $params);
    }

    /** @return void */
    public function warehouseAjaxMutation(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WarehouseSetupController verifies both mutation nonces.
        $request = AdminNonceSanitizer::sanitizeRequest(wp_unslash($_POST));
        $this->sendJson($this->warehouseMutation(
            isset($request['operation']) && is_string($request['operation'])
                ? $request['operation']
                : '',
            $request,
        ));
    }

    /** @return void */
    public function warehouseDefaultMutation(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WarehouseRegistryActionController owns capability and nonce authorization.
        $request = AdminNonceSanitizer::sanitizeRequest(wp_unslash($_POST));
        $stationId = isset($request['station_id']) && is_string($request['station_id'])
            ? $request['station_id']
            : '';
        $notice = $this->warehouseRegistry->mutate([
            'operation' => 'set_default',
            'station_id' => $stationId,
            'nonce' => $request['nonce'] ?? null,
        ]);
        if (in_array($notice, [ 'updated', 'not_changed' ], true)) {
            $this->sendJson([ 'ok' => true, 'station_id' => $stationId ]);
            return;
        }

        $status = 'forbidden' === $notice ? 403 : 409;
        $this->sendJson([ 'ok' => false, 'error' => $notice ], $status);
    }

    /**
     * WooCommerce caches calculated package rates in the customer session.
     * A changed global delivery profile must therefore invalidate that cache;
     * otherwise disabled methods remain visible until the package changes.
     *
     * @param mixed $oldValue
     * @param mixed $newValue
     */
    public function invalidateShippingCacheWhenProfileChanges($oldValue, $newValue): void
    {
        $oldProfile = is_array($oldValue) ? ($oldValue['delivery_profile'] ?? null) : null;
        $newProfile = is_array($newValue) ? ($newValue['delivery_profile'] ?? null) : null;
        $oldPayments = is_array($oldValue) ? ($oldValue['payment_methods'] ?? null) : null;
        $newPayments = is_array($newValue) ? ($newValue['payment_methods'] ?? null) : null;
        if (($oldProfile === $newProfile && $oldPayments === $newPayments) || ! class_exists('WC_Cache_Helper')) {
            return;
        }

        \WC_Cache_Helper::invalidate_cache_group('shipping');
    }

    /** @return void */
    public function connectionMutation(): void
    {
        $nonce = $this->post('nonce');
        $access = $this->guard->authorize('manage_woocommerce', self::CONNECTION_ACTION, $nonce);
        if ($access->isDenied()) {
            $this->sendJson([ 'ok' => false, 'error' => $access->getErrorCode() ], 403);
            return;
        }
        $credential = $this->post('ydwc_delivery_token');
        if (null !== $credential && ! is_string($credential)) {
            $this->sendJson([ 'ok' => false, 'error' => 'invalid_request' ], 400);
            return;
        }
        $mapsBrowserKey = $this->post('maps_browser_key');
        if (null !== $mapsBrowserKey && ! is_string($mapsBrowserKey)) {
            $this->sendJson([ 'ok' => false, 'error' => 'invalid_request' ], 400);
            return;
        }
        try {
            $this->connectionSettingsMutationActive = true;
            /** @var CandidateConnectionCheckAction $connection */
            $connection = $this->connection;
            $result = $connection->check(
                (string) $this->post('contour'),
                (string) $this->post('merchant_id'),
                (string) $credential,
                $mapsBrowserKey,
            );
        } finally {
            $this->connectionSettingsMutationActive = false;
        }
        $response = [
            'ok' => $result->isSuccessful(),
            'warehouse_count' => $result->warehouseCount(),
            'warehouses' => $result->warehouses(),
            'message' => $result->message(),
        ];
        if ($result->isSuccessful()) {
            try {
                $settings = $this->currentSettings();
                $overview = $this->overview->read($settings);
                $response['readiness'] = (new SettingsPageRenderer())->readiness(
                    $overview,
                    'admin.php?page=wc-settings&tab=shipping',
                    $settings['delivery_profile'],
                    'admin.php?page=' . WarehouseRegistryPageRenderer::PAGE_SLUG,
                    'admin.php?page=' . self::ADVANCED_PAGE_SLUG,
                    'admin.php?page=' . ShipmentRegistryPageRenderer::PAGE_SLUG,
                );
            } catch (Throwable $exception) {
                // The connection is already saved even if a checklist source is unavailable.
                (new WooCommerceErrorLogger())->error('admin.connection_readiness_failed', []);
            }
        }
        $this->sendJson($response, $result->isSuccessful() ? 200 : 400);
    }

    /** @return void */
    public function runtimeSettingsMutation(): void
    {
        $access = $this->guard->authorize(
            'manage_woocommerce',
            self::RUNTIME_SETTINGS_ACTION,
            $this->post('nonce'),
        );
        if ($access->isDenied()) {
            $this->sendJson([ 'ok' => false, 'error' => $access->getErrorCode() ], 403);
            return;
        }
        $section = $this->post('section');
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- AdminMutationGuard authorized the request above.
        $payload = is_string($section) ? $this->runtimeSettingsPayload($section, $_POST) : null;
        if (null === $payload) {
            $this->sendJson([ 'ok' => false, 'error' => 'invalid_request' ], 400);
            return;
        }

        try {
            $this->runtimeSettingsMutationActive = true;
            $this->runtimeSettings->save($section, $payload);
        } catch (InvalidArgumentException $exception) {
            $this->sendJson([ 'ok' => false, 'error' => 'invalid_request' ], 400);
            return;
        } catch (Throwable $exception) {
            $this->sendJson([ 'ok' => false, 'error' => 'save_failed' ], 409);
            return;
        } finally {
            $this->runtimeSettingsMutationActive = false;
        }

        $this->sendJson([ 'ok' => true, 'section' => $section ]);
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function warehouseMutation(string $operation, array $params): array
    {
        $params = AdminNonceSanitizer::sanitizeRequest($params);
        try {
            $command = $this->warehouseCommand($operation, $params);
        } catch (InvalidArgumentException $exception) {
            return $this->invalidWarehouseRequest();
        }

        return $this->warehouse->executeAuthorized(
            $command,
            $this->guard->authorize(
                WarehouseSetupController::CAPABILITY,
                WarehouseSetupController::NONCE_ACTION,
                $params['nonce'] ?? null,
            ),
            $this->guard->authorize(
                OnboardingWizard::CAPABILITY,
                OnboardingWizard::NONCE_ACTION,
                $params['onboarding_nonce'] ?? null,
            ),
        );
    }

    /** @param array<string,mixed> $params */
    private function warehouseCommand(string $operation, array $params): WarehouseSetupCommand
    {
        if (WarehouseSetupCommand::CREATE === $operation) {
            return WarehouseSetupCommand::create($this->warehouseRequest($params));
        }
        if (WarehouseSetupCommand::IMPORT === $operation) {
            if (! isset($params['station_id']) || ! is_string($params['station_id'])) {
                throw new InvalidArgumentException('A warehouse station ID is required.');
            }
            if (isset($params['merchant_id']) && ! is_string($params['merchant_id'])) {
                throw new InvalidArgumentException('A warehouse merchant ID is invalid.');
            }

            return WarehouseSetupCommand::import(
                $params['station_id'],
                isset($params['merchant_id']) ? $params['merchant_id'] : null,
            );
        }
        if (WarehouseSetupCommand::RECONCILE === $operation) {
            return WarehouseSetupCommand::reconcile();
        }
        if (WarehouseSetupCommand::RETRY === $operation) {
            return WarehouseSetupCommand::retry($this->warehouseRequest($params));
        }

        throw new InvalidArgumentException('Unknown warehouse setup operation.');
    }

    /** @return array<string,mixed> */
    private function invalidWarehouseRequest(): array
    {
        return [
            'schemaVersion'  => WarehouseSetupPresenter::SCHEMA_VERSION,
            'phase'          => 'pending',
            'mode'           => null,
            'allowedActions' => [],
            'errorCode'      => 'invalid_request',
        ];
    }

    /**
     * @param mixed $request
     * @return array<string,mixed>|null
     */
    private function restJson($request): ?array
    {
        if (! is_object($request) || ! is_callable([ $request, 'get_json_params' ])) {
            return null;
        }

        $params = $request->get_json_params();

        return is_array($params) ? $params : null;
    }

    /** @param array<string,mixed> $params */
    private function warehouseRequest(array $params): CreateWarehouseRequest
    {
        return CreateWarehouseRequest::fromRequest($params);
    }

    /**
     * The two plugin assets deliberately share the one installed entry-file
     * anchor. The URL bundle is rejected as a whole so an invalid anchor never
     * becomes a remotely loadable module reference.
     *
     * @return array{adapterUrl:string,styleUrl:string,ajaxUrl:string,restRoot:string,warehouseModuleUrl:string}|null
     */
    private function adminAssets(): ?array
    {
        $assets = [
            'adapterUrl' => $this->versionedAssetUrl('assets/build/admin.js'),
            'styleUrl' => $this->versionedAssetUrl('assets/build/admin.css'),
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'restRoot' => rest_url(self::REST_NAMESPACE . '/'),
            'warehouseModuleUrl' => $this->versionedAssetUrl('assets/build/warehouse-setup.js'),
        ];
        if (! is_string($assets['ajaxUrl']) || ! SafeWebUrl::isSafe($assets['ajaxUrl'])) {
            return null;
        }
        foreach ([ 'adapterUrl', 'styleUrl', 'restRoot', 'warehouseModuleUrl' ] as $key) {
            if (! is_string($assets[ $key ]) || ! SafeWebUrl::isSameOrigin($assets[ $key ], $assets['ajaxUrl'])) {
                return null;
            }
        }

        /** @var array{adapterUrl:string,styleUrl:string,ajaxUrl:string,restRoot:string,warehouseModuleUrl:string} $assets */

        return $assets;
    }

    private function versionedAssetUrl(string $relativePath): ?string
    {
        $anchor = $this->pluginFileAnchor();
        $url = plugins_url($relativePath, $anchor);
        if (! is_string($url) || '' === $url) {
            return null;
        }

        $version = (string) constant('YDWC_VERSION');
        $assetPath = dirname($anchor) . '/' . ltrim($relativePath, '/');
        if (is_readable($assetPath)) {
            $digest = hash_file('sha256', $assetPath);
            if (is_string($digest) && '' !== $digest) {
                $version = substr($digest, 0, 16);
            }
        }

        return $url . (false === strpos($url, '?') ? '?' : '&') . 'ver=' . rawurlencode($version);
    }

    private function pluginFileAnchor(): string
    {
        $anchor = constant('YDWC_PLUGIN_FILE');
        if (! is_string($anchor) || '' === trim($anchor) || ! is_file($anchor)) {
            throw new InvalidArgumentException('Plugin file anchor is invalid.');
        }

        return $anchor;
    }

    private static function merchantGuideUrl(): string
    {
        $pluginFile = constant('YDWC_PLUGIN_FILE');
        if (! is_string($pluginFile) || '' === trim($pluginFile)) {
            throw new InvalidArgumentException('Plugin file anchor is invalid.');
        }
        $url = plugins_url(self::MERCHANT_GUIDE_RELATIVE_PATH, $pluginFile);
        if (! is_string($url) || ! SafeWebUrl::isSafe($url)) {
            throw new InvalidArgumentException('Merchant guide URL is invalid.');
        }

        return $url;
    }

    /**
     * @param array{
     *     adapterUrl:string,
     *     styleUrl:string,
     *     ajaxUrl:string,
     *     restRoot:string,
     *     warehouseModuleUrl:string
     * }|null $assets
     * @return array<string,mixed>|null
     */
    private function clientConfig(?array $assets = null): ?array
    {
        $assets = $assets ?? $this->adminAssets();
        if (null === $assets) {
            return null;
        }
        $restNonce = wp_create_nonce('wp_rest');
        $actionNonces = [
            'connection' => wp_create_nonce(self::CONNECTION_ACTION),
            'onboarding' => wp_create_nonce(OnboardingWizard::NONCE_ACTION),
            'warehouse' => wp_create_nonce(WarehouseSetupController::NONCE_ACTION),
            'warehouseRegistry' => wp_create_nonce(WarehouseRegistryActionController::NONCE_ACTION),
            'runtimeSettings' => wp_create_nonce(self::RUNTIME_SETTINGS_ACTION),
        ];
        $allNonces = array_merge([ $restNonce ], array_values($actionNonces));
        if (count($allNonces) !== count(array_unique($allNonces))) {
            return null;
        }
        foreach ($allNonces as $nonce) {
            if (! is_string($nonce) || '' === $nonce) {
                return null;
            }
        }
        return [
            'ajaxUrl' => $assets['ajaxUrl'],
            'restRoot' => $assets['restRoot'],
            'warehouseModuleUrl' => $assets['warehouseModuleUrl'],
            'restNonce' => $restNonce,
            'actionNonces' => $actionNonces,
        ];
    }

    private function deliveryTokenInput(): string
    {
        $field = $this->warehouseTokenField->render();
        $field = str_replace('name="' . SecretStore::DELIVERY_API_TOKEN . '"', 'name="ydwc_delivery_token"', $field);
        return str_replace(
            '<input ',
            '<input class="regular-text" id="ydwc-delivery-token" ',
            $field,
        );
    }

    /** @return array<string,mixed> */
    private function currentSettings(): array
    {
        return (new WordPressOptionOnboardingSettingsStore($this->settings))->read();
    }

    /**
     * @param array<array-key,mixed> $post
     * @return array<string,string>|null
     */
    private function runtimeSettingsPayload(string $section, array $post): ?array
    {
        $fields = [
            ShipmentRuntimeSettingsCodec::SECTION_AUTOMATION => [
                'create_trigger',
                'payment_gateways',
                'delivered_status',
                'returned_status',
                'cancelled_status',
            ],
            ShipmentRuntimeSettingsCodec::SECTION_TECHNICAL => [
                'regular_interval_seconds',
                'retry_base_delay_seconds',
                'max_retries',
                'document_max_attempts',
                'document_retry_delay_seconds',
            ],
            ShipmentRuntimeSettingsCodec::SECTION_RETENTION => [
                'pdf_retention_days',
                'privacy_evidence_retention_days',
            ],
        ];
        if (! isset($fields[ $section ])) {
            return null;
        }

        $expected = array_merge([ 'action', 'nonce', 'section' ], $fields[ $section ]);
        foreach (array_keys($post) as $key) {
            if (! is_string($key) || ! in_array($key, $expected, true)) {
                return null;
            }
        }
        if (self::RUNTIME_SETTINGS_ACTION !== ($post['action'] ?? null)) {
            return null;
        }

        $payload = [];
        foreach ($fields[ $section ] as $field) {
            $value = $post[ $field ] ?? null;
            if (! is_string($value)) {
                return null;
            }
            $payload[ $field ] = wp_unslash($value);
        }

        return $payload;
    }

    /** @return array<string,string> */
    private function paymentGatewayChoices(): array
    {
        if (! function_exists('WC')) {
            return [];
        }
        $woo = WC();
        if (! is_object($woo) || ! is_callable([ $woo, 'payment_gateways' ])) {
            return [];
        }
        $registry = $woo->payment_gateways();
        if (! is_object($registry) || ! is_callable([ $registry, 'payment_gateways' ])) {
            return [];
        }
        $gateways = $registry->payment_gateways();
        if (! is_array($gateways)) {
            return [];
        }
        $choices = [];
        foreach ($gateways as $key => $gateway) {
            $id = is_string($key) ? $key : '';
            if (is_object($gateway) && isset($gateway->id) && is_string($gateway->id)) {
                $id = $gateway->id;
            }
            if (! PaymentMethodMapping::isValidGatewayId($id)) {
                continue;
            }
            $title = '';
            if (is_object($gateway) && is_callable([ $gateway, 'get_method_title' ])) {
                $title = (string) $gateway->get_method_title();
            } elseif (is_object($gateway) && is_callable([ $gateway, 'get_title' ])) {
                $title = (string) $gateway->get_title();
            }
            $title = trim(wp_strip_all_tags($title));
            $choices[ $id ] = '' === $title ? $id : $title;
        }

        return $choices;
    }

    /** @return mixed */
    private function post(string $key)
    {
        if ('nonce' === $key) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The caller passes this cleaned value to AdminMutationGuard.
            return isset($_POST['nonce']) && is_string($_POST['nonce'])
                // phpcs:ignore WordPress.Security.NonceVerification.Missing -- AdminMutationGuard verifies this nonce before any action.
                ? sanitize_text_field(wp_unslash($_POST['nonce']))
                : null;
        }
        if (in_array($key, [ 'ydwc_delivery_token', 'maps_browser_key' ], true)) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Authorized caller validates opaque credentials; text sanitization would alter secret bytes.
            return isset($_POST[ $key ]) ? wp_unslash($_POST[ $key ]) : null;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Authorized caller validates the selected settings value.
        return isset($_POST[ $key ]) && is_string($_POST[ $key ])
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce and capability are checked by the caller.
            ? sanitize_text_field(wp_unslash($_POST[ $key ]))
            : null;
    }

    /** @param array<string,mixed> $payload */
    private function sendJson(array $payload, int $status = 200): void
    {
        wp_send_json($payload, $status);
    }
}
