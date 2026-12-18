<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Module\Checkout;

use InvalidArgumentException;
use LogicException;
use Throwable;
use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Yandex\Delivery\WooCommerce\Checkout\Package\Identity\PackageIdentityFactory;
use Yandex\Delivery\WooCommerce\Checkout\Package\Input\IncompleteCheckoutAddress;
use Yandex\Delivery\WooCommerce\Checkout\Point\Endpoint\PickupGroupSearchIdentity;
use Yandex\Delivery\WooCommerce\Checkout\Point\Endpoint\PickupPointPublicView;
use Yandex\Delivery\WooCommerce\Checkout\Security\CheckoutSessionGuard;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\PackageIdentity;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\PackageScope;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Order\Package\InternalShippingItemMeta;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Order\Package\OrderPackageShippingItemMapper;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Order\Package\ShippingItemPackageMetadataWriter;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Checkout\Presentation\ClassicGroupPackageView;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Checkout\Presentation\UnifiedGroupPackageProjector;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Session\PreparedGroupSelectionCodec;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Session\WooSessionGroupPreviewStore;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Session\WooSessionGroupSelectionStore;
use Yandex\Delivery\WooCommerce\Domain\Dto\SelectionSnapshot;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Composition\Checkout\WordPressCheckoutTrustSource;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Composition\Checkout\WordPressSelectionMutation;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Concurrency\WpAdvisoryLock;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Logging\WooCommerceErrorLogger;
use Yandex\Delivery\WooCommerce\Module\Bootstrap\FeatureModule;
use Yandex\Delivery\WooCommerce\Ports\ErrorLogger;
use Yandex\Delivery\WooCommerce\Security\ModuleScriptTagRewriter;
use Yandex\Delivery\WooCommerce\Security\SafeWebUrl;

/**
 * Live checkout composition boundary.  It owns WordPress hooks and the native
 * Store API extension, but deliberately delegates selection and quote policy
 * to the already-tested checkout services supplied by composition.
 */
final class CheckoutModule implements FeatureModule
{
    public const STORE_NAMESPACE      = 'yandex-delivery';
    public const EVIDENCE_META        = InternalShippingItemMeta::PREPARED_EVIDENCE;
    public const EVIDENCE_HASH_META   = InternalShippingItemMeta::PREPARED_EVIDENCE_HASH;
    public const AGGREGATE_META       = InternalShippingItemMeta::AGGREGATE_EVIDENCE;
    public const AGGREGATE_HASH_META  = InternalShippingItemMeta::AGGREGATE_EVIDENCE_HASH;
    private const MAX_MUTATION_BYTES  = 4096;
    private const MAX_IDENTITY_LENGTH = 191;

    /** @var callable|null */ private $selectionMutation;
    /** @var CheckoutRuntimeContext|null */ private $runtimeContext;
    /** @var callable|null */ private $preparedOrderEvidence;
    /** @var OrderPackageShippingItemMapper|null */ private $itemMapper;
    /** @var PackageIdentityFactory */ private $identityFactory;
    /** @var CheckoutSessionGuard|null */ private $guard;
    /** @var callable|null */ private $blockCheckoutDetector;
    /** @var ClassicGroupPackageView */ private $classicGroupPackageView;
    /** @var UnifiedGroupPackageProjector */ private $groupPackageProjector;
    /** @var array<string, mixed> */ private $storeResponse = [ 'schema_version' => 1 ];
    /** @var bool */ private $registered                    = false;
    /** @var ErrorLogger|null */ private $logger;

    /**
     * @param callable|null $selectionMutation Receives strict Classic or Store API mutation data.
     * @param callable|null $preparedOrderEvidence Receives the order and returns one validated aggregate/legs snapshot.
     * @param callable|null $blockCheckoutDetector Overrides current-post block detection in isolated tests.
     */
    public function __construct(
        ?callable $selectionMutation = null,
        ?callable $preparedOrderEvidence = null,
        ?OrderPackageShippingItemMapper $itemMapper = null,
        ?PackageIdentityFactory $identities = null,
        ?CheckoutSessionGuard $guard = null,
        ?callable $blockCheckoutDetector = null,
        ?UnifiedGroupPackageProjector $groupPackageProjector = null,
        ?ClassicGroupPackageView $classicGroupPackageView = null,
        ?ErrorLogger $logger = null
    ) {
        $this->selectionMutation     = $selectionMutation;
        $this->runtimeContext        = $selectionMutation instanceof CheckoutRuntimeContext ? $selectionMutation : null;
        $this->preparedOrderEvidence = $preparedOrderEvidence
            ?? ($selectionMutation instanceof WordPressSelectionMutation
                ? [ $selectionMutation, 'preparedOrderEvidence' ]
                : null);
        $this->itemMapper            = $itemMapper;
        $this->identityFactory       = $identities ?? new PackageIdentityFactory();
        $this->guard                 = $guard;
        $this->blockCheckoutDetector = $blockCheckoutDetector;
        $this->groupPackageProjector = $groupPackageProjector ?? new UnifiedGroupPackageProjector();
        $this->classicGroupPackageView = $classicGroupPackageView
            ?? new ClassicGroupPackageView($this->groupPackageProjector);
        $this->logger = $logger;
    }

    /**
     * The bootstrap-safe module. Deployments inject policy collaborators through
     * the constructor; the empty composition still registers only safe hooks.
     */
    public static function forWordPress(): self
    {
        $secret = function_exists('wp_salt') ? (string) wp_salt('auth') : '';
        if ('' === $secret && defined('AUTH_SALT')) {
            $secret = (string) AUTH_SALT;
        }
        if ('' === $secret) {
            throw new LogicException('WordPress authentication salt is unavailable.');
        }
        $guard     = new CheckoutSessionGuard(new WordPressCheckoutTrustSource(), $secret);
        $logger    = new WooCommerceErrorLogger();
        $selection = new WordPressSelectionMutation(
            null,
            $logger,
            new PickupGroupSearchIdentity($secret),
            $guard,
            new WpAdvisoryLock(null, null, 20),
        );
        return new self(
            $selection,
            null,
            new OrderPackageShippingItemMapper(new ShippingItemPackageMetadataWriter()),
            new PackageIdentityFactory(),
            $guard,
            null,
            null,
            null,
            $logger,
        );
    }

    public function register(): void
    {
        if ($this->registered) {
            return;
        }
        if (function_exists('add_filter')) {
            add_filter(
                'woocommerce_shipping_methods',
                [
                    '\\Yandex\\Delivery\\WooCommerce\\Infrastructure\\WooCommerce\\Shipping\\YandexShippingMethod',
                    'register',
                ],
            );
            add_filter('woocommerce_hidden_order_itemmeta', [ $this, 'hideInternalShippingItemMeta' ], 10, 1);
            add_filter('yandex_delivery_checkout_prepare_package', [ $this, 'prepareShippingPackage' ], 10, 2);
            add_filter(
                'woocommerce_cart_shipping_packages',
                [ $this, 'addShippingRateCacheContext' ],
                PHP_INT_MAX,
                1,
            );
            add_filter('woocommerce_cart_shipping_method_full_label', [ $this, 'classicPickupPriceLabel' ], 10, 2);
            add_filter('script_loader_tag', [ $this, 'moduleScriptTag' ], 10, 3);
            add_filter('rest_post_dispatch', [ $this, 'projectStoreApiShippingPackages' ], 10, 3);
        }
        if (function_exists('add_action')) {
            add_action('rest_api_init', [ $this, 'registerRestRoutes' ]);
            add_action('wp_enqueue_scripts', [ $this, 'enqueueAssets' ]);
            if (function_exists('did_action') && 0 < did_action('woocommerce_blocks_loaded')) {
                $this->registerStoreApiExtension();
            } else {
                add_action('woocommerce_blocks_loaded', [ $this, 'registerStoreApiExtension' ]);
            }
            add_action('woocommerce_after_checkout_validation', [ $this, 'validateClassicCheckout' ], 10, 2);
            add_action('woocommerce_after_shipping_rate', [ $this, 'renderClassicGroupMount' ], 10, 2);
            add_action(
                'woocommerce_before_template_part',
                [ $this, 'beginClassicShippingPackageTemplate' ],
                10,
                4,
            );
            add_action(
                'woocommerce_review_order_before_shipping',
                [ $this, 'beginClassicGroupPackageProjection' ],
                PHP_INT_MAX,
            );
            add_action(
                'woocommerce_review_order_after_shipping',
                [ $this, 'endClassicGroupPackageProjection' ],
                -9999,
            );
            add_action(
                'woocommerce_cart_totals_before_shipping',
                [ $this, 'beginClassicGroupPackageProjection' ],
                PHP_INT_MAX,
            );
            add_action(
                'woocommerce_cart_totals_after_shipping',
                [ $this, 'endClassicGroupPackageProjection' ],
                -9999,
            );
            add_action('woocommerce_checkout_create_order', [ $this, 'prepareClassicOrder' ], 10, 2);
            add_action('woocommerce_checkout_create_order_line_item', [ $this, 'persistLinePackageKey' ], 10, 4);
            add_action('woocommerce_store_api_checkout_update_order_meta', [ $this, 'prepareStoreDraftOrder' ], 10, 1);
            add_action(
                'woocommerce_store_api_checkout_update_customer_from_request',
                [ $this, 'prepareStorePayment' ],
                10,
                2,
            );
            add_action(
                'woocommerce_store_api_checkout_update_order_from_request',
                [ $this, 'prepareStoreOrder' ],
                10,
                2,
            );
            add_action('woocommerce_checkout_order_processed', [ $this, 'cleanupClassicOrder' ], 10, 3);
            add_action('woocommerce_store_api_checkout_order_processed', [ $this, 'cleanupStoreOrder' ], 10, 1);
        }
        $this->registered = true;
    }

    /**
     * Keeps plugin implementation evidence out of WooCommerce's standard order-item metadata list.
     *
     * @param array<int, string> $hiddenOrderItemMeta
     * @return array<int, string>
     */
    public function hideInternalShippingItemMeta(array $hiddenOrderItemMeta): array
    {
        return array_values(array_unique(array_merge($hiddenOrderItemMeta, InternalShippingItemMeta::keys())));
    }

    /** Registers only the Classic REST selection route; Store uses native extensions. */
    public function registerRestRoutes(): void
    {
        if (! function_exists('register_rest_route')) {
            return;
        }
        if ($this->selectionMutation instanceof WordPressSelectionMutation) {
            $this->selectionMutation->registerPickupSearch();
        }
        register_rest_route(
            'yandex-delivery/v1',
            '/checkout/classic/selection',
            [
                'methods'             => 'POST',
                'callback'            => [ $this, 'handleClassicRequest' ],
                'permission_callback' => [ $this, 'canUpdateClassicSelection' ],
            ],
        );
    }

    /**
     * Guest checkout uses a verified nonce and the active WooCommerce cart,
     * rather than an administrator capability. Mutation checks run again in the handler.
     *
     * @param mixed $request
     */
    public function canUpdateClassicSelection($request): bool
    {
        try {
            $guard = $this->guard;
            if (null === $guard || null !== $this->header([ 'HTTP_CART_TOKEN', 'HTTP_NONCE' ])) {
                return false;
            }
            $this->verifyClassicNonce($request);
            $guard->guardClassic();
            return true;
        } catch (Throwable $exception) {
            return false;
        }
    }

    /**
     * @param mixed $request
     * @return mixed
     */
    public function handleClassicRequest($request)
    {
        try {
            if (null !== $this->header([ 'HTTP_CART_TOKEN', 'HTTP_NONCE' ])) {
                throw new InvalidArgumentException('Classic checkout does not accept Store API credentials.');
            }
            $this->verifyClassicNonce($request);
            $data   = $this->requestData($request);
            try {
                $result = $this->dispatchClassic($data);
            } catch (Throwable $exception) {
                $this->report('checkout.classic_dispatch_failed', 'classic_dispatch', $exception);
                throw $exception;
            }
            return $this->response($result, 200);
        } catch (Throwable $exception) {
            return $this->response(
                [
                    'schema_version' => 1,
                    'error'          => [
                        'code'      => 'invalid_request',
                        'retriable' => false,
                        'message'   => __(
                            'The pickup point could not be updated. Refresh checkout and try again.',
                            'yandex-delivery-for-woocommerce',
                        ),
                    ],
                ],
                400,
            );
        }
    }

    /** Native Woo 7.3 Store API registration; there is intentionally no custom Store selection route. */
    public function registerStoreApiExtension(): void
    {
        if (
            ! function_exists('woocommerce_store_api_register_endpoint_data')
            || ! function_exists('woocommerce_store_api_register_update_callback')
        ) {
            return;
        }
        woocommerce_store_api_register_endpoint_data(
            [
                'endpoint'        => 'cart',
                'namespace'       => self::STORE_NAMESPACE,
                'schema_callback' => [ $this, 'storeSchema' ],
                'data_callback'   => [ $this, 'storeData' ],
                'schema_type'     => defined('ARRAY_A') ? ARRAY_A : 'ARRAY_A',
            ],
        );
        woocommerce_store_api_register_update_callback(
            [
                'namespace' => self::STORE_NAMESPACE,
                'callback'  => [ $this, 'dispatchStoreUpdate' ],
            ],
        );
    }

    /** @return array<string, mixed> */
    public function storeSchema(): array
    {
        return [
            'schema_version' => [
                'type'     => 'integer',
                'readonly' => true,
            ],
            'group'          => [
                'type'     => [ 'object', 'null' ],
                'readonly' => true,
            ],
            'mutation'       => [
                'type'     => [ 'object', 'null' ],
                'readonly' => true,
            ],
        ];
    }
    /** @return array<string, mixed> */
    public function storeData(): array
    {
        $group = null;
        if (null !== $this->runtimeContext) {
            $group = $this->runtimeContext->checkoutGroup();
        }
        return [
            'schema_version' => 1,
            'group'          => $group,
            'mutation'       => array_key_exists('operation', $this->storeResponse) ? $this->storeResponse : null,
        ];
    }

    /** @param array<string, mixed> $data */
    public function dispatchStoreUpdate(array $data): void
    {
        try {
            $this->handleStoreUpdate($data);
        } catch (InvalidArgumentException $exception) {
            if (class_exists(RouteException::class)) {
                $message = __(
                    'The Yandex Delivery selection is no longer current. Review the delivery option and try again.',
                    'yandex-delivery-for-woocommerce',
                );
                throw new RouteException(
                    'yandex_delivery_invalid_checkout_selection',
                    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- WooCommerce escapes route errors at output.
                    $message,
                    400,
                );
            }

            throw $exception;
        }
    }

    /** @param array<string, mixed> $data */
    public function handleStoreUpdate(array $data): void
    {
        $data = $this->strictMutation($data);
        if (null === $this->guard) {
            throw new InvalidArgumentException('Checkout Store guard is unavailable.');
        }
        $credentials = $this->storeCredentials();
        $checkout    = $this->guard->guardStoreApi($credentials['cart_token'], $credentials['nonce']);
        if (null === $this->selectionMutation) {
            throw new InvalidArgumentException('Checkout Store mutation is unavailable.');
        }
        $result = call_user_func($this->selectionMutation, $data, $checkout);
        if (! is_array($result)) {
            throw new InvalidArgumentException('Checkout Store mutation produced an unsafe response.');
        }
        $this->storeResponse = $this->safeResponse($result);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function dispatchClassic(array $data): array
    {
        $data = $this->strictMutation($data);
        if (null === $this->guard) {
            throw new InvalidArgumentException('Classic checkout guard is unavailable.');
        }
        $checkout = $this->guard->guardClassic();
        if (null === $this->selectionMutation) {
            throw new InvalidArgumentException('Checkout selection is unavailable.');
        }
        $result = call_user_func($this->selectionMutation, $data, $checkout);
        if (! is_array($result)) {
            throw new InvalidArgumentException('Checkout selection produced an unsafe response.');
        }
        $response = $this->safeResponse($result);
        $response['group'] = null === $this->runtimeContext
            ? null
            : $this->runtimeContext->checkoutGroup();

        return $response;
    }

    /**
     * @param object $order
     * @param mixed $postedData
     */
    public function prepareClassicOrder($order, $postedData = null): void
    {
        $this->persistOrder($order, false);
    }
    /**
     * Store API calls update_order_meta for both GET draft hydration and the
     * final POST. A draft is allowed to exist before a pickup point is chosen,
     * so strict checkout evidence must not be prepared on this lifecycle hook.
     *
     * @param object $order
     */
    public function prepareStoreDraftOrder($order): void
    {
    }

    /**
     * @param object $customer WooCommerce has already applied request addresses.
     * @param mixed $request Native Store API checkout request.
     */
    public function prepareStorePayment($customer, $request): void
    {
        if (! $this->selectionMutation instanceof WordPressSelectionMutation) {
            return;
        }
        try {
            if (! $this->selectionMutation->hasYandexDeliveryGroup()) {
                return;
            }
            $guard = $this->guard;
            if (null === $guard || ! is_object($request) || ! method_exists($request, 'get_param')) {
                throw new InvalidArgumentException('Store API payment context is unavailable.');
            }
            $credentials = $this->storeCredentials();
            $checkout = $guard->guardStoreApi($credentials['cart_token'], $credentials['nonce']);
            $this->selectionMutation->prepareStorePayment($request->get_param('payment_method'), $checkout);
        } catch (Throwable $exception) {
            $this->report('checkout.payment_prepare_failed', 'store_payment_prepare', $exception);
            if (class_exists(RouteException::class)) {
                throw new RouteException(
                    'yandex_delivery_invalid_checkout_selection',
                    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- WooCommerce escapes route errors at output.
                    __(
                        'The Yandex Delivery selection is no longer current. Review the delivery option and try again.',
                        'yandex-delivery-for-woocommerce',
                    ),
                    400,
                );
            }
            throw $exception;
        }
    }

    /**
     * Woo 7.3 calls update_order_from_request only for the final checkout POST,
     * after draft hydration and before core order validation/payment.
     *
     * @param object $order
     * @param mixed  $request
     */
    public function prepareStoreOrder($order, $request = null): void
    {
        try {
            $this->persistOrder($order, true);
        } catch (Throwable $exception) {
            $this->report('checkout.order_prepare_failed', 'store_order_prepare', $exception);
            if (class_exists(RouteException::class)) {
                $message = __(
                    'The Yandex Delivery selection is no longer current. Review the delivery option and try again.',
                    'yandex-delivery-for-woocommerce',
                );
                throw new RouteException(
                    'yandex_delivery_invalid_checkout_selection',
                    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- WooCommerce escapes route errors at output.
                    $message,
                    400,
                );
            }

            throw $exception;
        }
    }

    /**
     * Persists the package marker required by the post-checkout trust boundary.
     *
     * @param object              $item Order line item being created.
     * @param string              $cartItemKey WooCommerce cart-item identity.
     * @param array<string,mixed> $values Cart item values.
     * @param object              $order Order being created.
     */
    public function persistLinePackageKey($item, string $cartItemKey, array $values, $order): void
    {
        if (! is_object($item) || ! method_exists($item, 'update_meta_data') || '' === trim($cartItemKey)) {
            throw new InvalidArgumentException('Checkout order line cannot store its package marker.');
        }
        if (! function_exists('WC')) {
            throw new InvalidArgumentException('WooCommerce shipping packages are unavailable.');
        }
        $wc = WC();
        $shipping = is_object($wc) && method_exists($wc, 'shipping')
            ? $wc->shipping()
            : (is_object($wc) && isset($wc->shipping) ? $wc->shipping : null);
        $packages = is_object($shipping) && method_exists($shipping, 'get_packages')
            ? $shipping->get_packages()
            : null;
        if (! is_array($packages)) {
            throw new InvalidArgumentException('WooCommerce shipping packages are unavailable.');
        }
        $packageKeys = [];
        foreach ($packages as $package) {
            if (
                ! is_array($package)
                || ! isset($package['contents'])
                || ! is_array($package['contents'])
                || ! array_key_exists($cartItemKey, $package['contents'])
            ) {
                continue;
            }
            $packageKeys[] = $this->identityFactory->getPackageKey($package);
        }
        $packageKeys = array_values(array_unique($packageKeys));
        if ([] === $packageKeys) {
            return;
        }
        if (1 !== count($packageKeys)) {
            throw new InvalidArgumentException('Checkout order line package membership is ambiguous.');
        }
        $item->update_meta_data('_ydwc_package_key', $packageKeys[0]);
    }

    /**
     * @param mixed $data
     * @param object $errors
     */
    public function validateClassicCheckout($data, $errors): void
    {
        if ($this->selectionMutation instanceof WordPressSelectionMutation) {
            $this->selectionMutation->validateClassicCheckout($data, $errors);
        }
    }

    /**
     * @param array<string, mixed> $package
     * @return array<string, mixed>
     */
    public function prepareShippingPackage(array $package, int $instanceId): array
    {
        if (null === $this->runtimeContext) {
            return $package;
        }
        try {
            return $this->runtimeContext->prepareShippingPackage($package, $instanceId);
        } catch (Throwable $exception) {
            $this->report('checkout.package_prepare_failed', 'package_prepare', $exception);
            unset(
                $package['yandex_delivery_quote_snapshot'],
                $package['yandex_delivery_pickup_quote_snapshot'],
                $package['yandex_delivery_pickup_bootstrap'],
                $package['yandex_delivery_courier_group_rate'],
                $package['yandex_delivery_courier_group_bootstrap'],
                $package['yandex_delivery_pickup_group_rate'],
                $package['yandex_delivery_pickup_group_bootstrap'],
            );

            return $package;
        }
    }

    /**
     * Makes Woo recalculate Yandex rates after the selected payment gateway
     * changes, so the prepared group uses the same payment context as checkout.
     *
     * @param array<int|string, mixed> $packages
     * @return array<int|string, mixed>
     */
    public function addShippingRateCacheContext(array $packages): array
    {
        if (! $this->runtimeContext instanceof WordPressSelectionMutation) {
            return $packages;
        }
        try {
            $context = $this->runtimeContext->shippingRateCacheContext();
        } catch (Throwable $exception) {
            $this->report('checkout.shipping_cache_context_failed', 'shipping_cache_context', $exception);

            return $packages;
        }
        if (1 !== preg_match('/^[a-f0-9]{64}$/', $context)) {
            return $packages;
        }
        $checkout = $this->isCheckoutPricingRequest();
        foreach ($packages as $position => $package) {
            if (is_array($package)) {
                if ($checkout) {
                    $packages[$position]['_ydwc_checkout_city_price'] = true;
                }
                $packages[ $position ]['_ydwc_payment_context'] = $context;
            }
        }

        return $packages;
    }

    private function isCheckoutPricingRequest(): bool
    {
        return (function_exists('is_checkout') && is_checkout())
            || (defined('REST_REQUEST') && REST_REQUEST && isset($_SERVER['HTTP_X_YDWC_CHECKOUT'])
                && '1' === sanitize_text_field(wp_unslash($_SERVER['HTTP_X_YDWC_CHECKOUT'])));
    }

    /** @param mixed $rate */
    public function classicPickupPriceLabel(string $label, $rate): string
    {
        if (
            ! function_exists('is_checkout') || ! is_checkout() || ! is_object($rate)
            || ! method_exists($rate, 'get_meta_data') || ! method_exists($rate, 'get_id')
            || ! method_exists($rate, 'get_cost')
            || 0 !== strpos($rate->get_id(), 'yandex_delivery_pickup:')
        ) {
            return $label;
        }
        $metadata = $rate->get_meta_data();
        if ('owner' !== ($metadata['_ydwc_group_role'] ?? null)) {
            return $label;
        }
        $priced = 'yes' === ($metadata['_ydwc_pickup_estimate_available'] ?? null)
            || isset($metadata['_ydwc_aggregate_fingerprint']);
        if ($priced && 0.0 === (float) $rate->get_cost()) {
            $label .= ' — ' . wc_price(0);
        }
        $customer = WC()->customer;
        $city = $customer ? $customer->get_shipping_city() : '';
        return '<span data-ydwc-pickup-city="' . esc_attr($city) . '">' . $label . '</span>';
    }

    /**
     * Starts a customer-only Classic projection. Calculated packages and the
     * chosen shipping methods remain unchanged for totals and order creation.
     */
    public function beginClassicGroupPackageProjection(): void
    {
        $this->classicGroupPackageView->end();
        $group = $this->checkoutGroupProjection();
        if (null === $group || ! function_exists('WC')) {
            return;
        }

        $wc = WC();
        $shipping = is_object($wc) && method_exists($wc, 'shipping')
            ? $wc->shipping()
            : (is_object($wc) && isset($wc->shipping) ? $wc->shipping : null);
        $packages = is_object($shipping) && method_exists($shipping, 'get_packages')
            ? $shipping->get_packages()
            : null;
        $chosen = is_object($wc) && isset($wc->session) && $wc->session instanceof \WC_Session
            ? $wc->session->get('chosen_shipping_methods', [])
            : null;
        if (! is_array($packages) || ! is_array($chosen)) {
            return;
        }

        $this->classicGroupPackageView->begin(
            $packages,
            $group['fingerprint'],
            $group['leg_count'],
            $chosen,
        );
    }

    /**
     * @param mixed $templateName
     * @param mixed $templatePath
     * @param mixed $located
     * @param mixed $arguments
     */
    public function beginClassicShippingPackageTemplate($templateName, $templatePath, $located, $arguments): void
    {
        unset($templatePath, $located);
        if ('cart/cart-shipping.php' !== $templateName || ! is_array($arguments) || ! isset($arguments['index'])) {
            return;
        }

        // Modern WooCommerce no longer calls the shipping-package-name filter.
        // The template boundary still identifies each row on all supported versions.
        $this->classicGroupPackageView->filterPackageName('', $arguments['index'], null);
    }

    public function endClassicGroupPackageProjection(): void
    {
        $this->classicGroupPackageView->end();
    }

    /**
     * Removes only complete, server-identified Yandex companion packages from
     * the Store API customer projection. WooCommerce's calculated packages,
     * chosen methods and order shipping items are not mutated.
     *
     * @param mixed $response
     * @param mixed $server
     * @param mixed $request
     * @return mixed
     */
    public function projectStoreApiShippingPackages($response, $server, $request)
    {
        unset($server);
        if (
            ! is_object($request)
            || ! method_exists($request, 'get_route')
            || 1 !== preg_match('#^/wc/store/v[0-9]+/cart(?:/|$)#', (string) $request->get_route())
            || ! is_object($response)
            || ! method_exists($response, 'get_data')
            || ! method_exists($response, 'set_data')
        ) {
            return $response;
        }

        $data = $response->get_data();
        if (! is_array($data) || ! isset($data['shipping_rates']) || ! is_array($data['shipping_rates'])) {
            return $response;
        }
        $originalRates = $data['shipping_rates'];
        $projectionPackages = $this->storeApiProjectionPackages($originalRates);
        $data['shipping_rates'] = $this->projectPendingStoreApiRatePrices($originalRates, $projectionPackages);
        $group = $this->storeResponseGroupProjection($data);
        if (null === $group) {
            if ($originalRates !== $data['shipping_rates']) {
                $response->set_data($data);
            }

            return $response;
        }

        $suppressed = $this->groupPackageProjector->suppressedPackageKeys(
            $projectionPackages,
            $group['fingerprint'],
            $group['leg_count'],
        );
        if ([] === $suppressed) {
            if ($originalRates !== $data['shipping_rates']) {
                $response->set_data($data);
            }

            return $response;
        }

        $suppressed = array_fill_keys($suppressed, true);
        foreach ($data['shipping_rates'] as $key => $package) {
            if (isset($suppressed[ (string) $key ])) {
                unset($data['shipping_rates'][ $key ]);
            }
        }
        $data['shipping_rates'] = array_values($data['shipping_rates']);
        $response->set_data($data);

        return $response;
    }

    /**
     * WooCommerce omits private shipping-rate metadata from current Store API
     * responses. Use the matching native rates for projection only; never add
     * their private metadata to the public response or mutate Woo's packages.
     *
     * @param array<int|string, mixed> $packages
     * @return array<int|string, mixed>
     */
    private function storeApiProjectionPackages(array $packages): array
    {
        if (! function_exists('WC')) {
            return $packages;
        }
        $wc = WC();
        if (! is_object($wc)) {
            return $packages;
        }
        $shipping = method_exists($wc, 'shipping') ? $wc->shipping() : ($wc->shipping ?? null);
        $nativePackages = is_object($shipping) && method_exists($shipping, 'get_packages')
            ? $shipping->get_packages()
            : [];
        $nativePackages = is_array($nativePackages) ? $nativePackages : [];
        foreach ($packages as $packageKey => $package) {
            if (! is_array($package) || ! isset($package['shipping_rates']) || ! is_array($package['shipping_rates'])) {
                continue;
            }
            $packageId = $package['package_id'] ?? null;
            $nativePackage = (is_int($packageId) || (is_string($packageId) && ctype_digit($packageId)))
                ? ($nativePackages[$packageId] ?? [])
                : [];
            $nativeRates = is_array($nativePackage) && is_array($nativePackage['rates'] ?? null)
                ? $nativePackage['rates']
                : [];
            foreach ($package['shipping_rates'] as $rateKey => $rate) {
                if (! is_array($rate)) {
                    continue;
                }
                $rateId = $rate['rate_id'] ?? null;
                $nativeRate = is_string($rateId) ? ($nativeRates[$rateId] ?? null) : null;
                $metadata = is_object($nativeRate)
                    && method_exists($nativeRate, 'get_id')
                    && method_exists($nativeRate, 'get_meta_data')
                    && $rateId === $nativeRate->get_id()
                        ? $nativeRate->get_meta_data()
                        : [];
                $rate['meta_data'] = [];
                foreach (is_array($metadata) ? $metadata : [] as $key => $value) {
                    $rate['meta_data'][] = [ 'key' => (string) $key, 'value' => $value ];
                }
                $package['shipping_rates'][$rateKey] = $rate;
            }
            $packages[$packageKey] = $package;
        }

        return $packages;
    }

    /**
     * A bootstrap rate has to remain numerically zero inside WooCommerce until
     * its exact quote exists. Store API clients must not present that internal
     * placeholder as free delivery.
     *
     * @param array<int|string, mixed> $packages
     * @param array<int|string, mixed> $projectionPackages
     * @return array<int|string, mixed>
     */
    private function projectPendingStoreApiRatePrices(array $packages, array $projectionPackages): array
    {
        foreach ($packages as $packageKey => $package) {
            if (! is_array($package) || ! isset($package['shipping_rates']) || ! is_array($package['shipping_rates'])) {
                continue;
            }
            foreach ($package['shipping_rates'] as $rateKey => $rate) {
                $projectionRate = $projectionPackages[$packageKey]['shipping_rates'][$rateKey] ?? null;
                if (! is_array($rate) || ! is_array($projectionRate) || ! $this->isPendingStoreApiRate($projectionRate)) {
                    continue;
                }
                $rate['price'] = '';
                $package['shipping_rates'][ $rateKey ] = $rate;
            }
            $packages[ $packageKey ] = $package;
        }

        return $packages;
    }

    /** @param array<string, mixed> $rate */
    private function isPendingStoreApiRate(array $rate): bool
    {
        $rateId = $rate['rate_id'] ?? null;
        $price  = $rate['price'] ?? null;
        if (
            ! is_string($rateId)
            || 1 !== preg_match('/^yandex_delivery_(?:courier|pickup):(?:0|[1-9][0-9]*)$/', $rateId)
            || ! is_scalar($price)
            || 0.0 !== (float) $price
        ) {
            return false;
        }
        $metadata = $rate['meta_data'] ?? null;
        if (! is_array($metadata)) {
            return false;
        }
        $pending = false;
        foreach ($metadata as $entry) {
            $entry = $this->responseObject($entry);
            if (null === $entry || 'yes' !== ($entry['value'] ?? null)) {
                continue;
            }
            if ('_ydwc_pickup_estimate_available' === ($entry['key'] ?? null) && $this->isCheckoutPricingRequest()) {
                return false;
            }
            if (
                in_array(
                    $entry['key'] ?? null,
                    [
                        '_ydwc_pickup_selection_required',
                        '_ydwc_courier_address_required',
                    ],
                    true,
                )
            ) {
                $pending = true;
            }
        }

        return $pending;
    }

    /** @return array{fingerprint: string, leg_count: int}|null */
    private function checkoutGroupProjection(): ?array
    {
        if (null === $this->runtimeContext) {
            return null;
        }
        try {
            $group = $this->runtimeContext->checkoutGroup();
        } catch (Throwable $exception) {
            $this->report('checkout.group_projection_failed', 'group_projection', $exception);
            return null;
        }

        return $this->groupProjectionIdentity($group);
    }

    /**
     * @param array<string, mixed> $data
     * @return array{fingerprint: string, leg_count: int}|null
     */
    private function storeResponseGroupProjection(array $data): ?array
    {
        $extensions = $this->responseObject($data['extensions'] ?? null);
        $extension  = null === $extensions
            ? null
            : $this->responseObject($extensions[ self::STORE_NAMESPACE ] ?? null);
        $group = null === $extension ? null : ($extension['group'] ?? null);

        return $this->groupProjectionIdentity($group);
    }

    /**
     * @param mixed $group
     * @return array{fingerprint: string, leg_count: int}|null
     */
    private function groupProjectionIdentity($group): ?array
    {
        $group       = $this->responseObject($group);
        $fingerprint = null === $group ? null : ($group['fingerprint'] ?? null);
        $legCount    = null === $group ? null : ($group['leg_count'] ?? null);
        if (
            ! is_string($fingerprint)
            || 1 !== preg_match('/^[a-f0-9]{64}$/', $fingerprint)
            || ! is_int($legCount)
            || 1 >= $legCount
        ) {
            return null;
        }

        return [
            'fingerprint' => $fingerprint,
            'leg_count'   => $legCount,
        ];
    }

    /**
     * Store API schema objects become stdClass values inside WP_REST_Response.
     *
     * @param mixed $value
     * @return array<string, mixed>|null
     */
    private function responseObject($value): ?array
    {
        if ($value instanceof \stdClass) {
            return get_object_vars($value);
        }

        return is_array($value) ? $value : null;
    }

    /**
     * @param mixed $shippingRate
     * @param mixed $packageIndex
     */
    public function renderClassicGroupMount($shippingRate, $packageIndex): void
    {
        $rateId = is_object($shippingRate) && method_exists($shippingRate, 'get_id')
            ? (string) $shippingRate->get_id()
            : '';
        if (
            1 !== preg_match('/^yandex_delivery_pickup:(?:0|[1-9][0-9]*)$/', $rateId)
            || ! function_exists('WC')
            || null === $this->runtimeContext
            || ! is_scalar($packageIndex)
        ) {
            return;
        }
        $wc     = WC();
        $chosen = is_object($wc) && isset($wc->session) && $wc->session instanceof \WC_Session
            ? $wc->session->get('chosen_shipping_methods', [])
            : [];
        if (
            ! is_array($chosen)
            || ! isset($chosen[ $packageIndex ])
            || ! is_string($chosen[ $packageIndex ])
            || ! hash_equals($rateId, $chosen[ $packageIndex ])
            || ! is_object($shippingRate)
            || ! method_exists($shippingRate, 'get_meta_data')
        ) {
            return;
        }
        $metadata = $shippingRate->get_meta_data();
        if (! is_array($metadata) || 'owner' !== ($metadata['_ydwc_group_role'] ?? null)) {
            return;
        }
        $packageKey = $metadata['_ydwc_package_key'] ?? null;
        $instanceId = $metadata['_ydwc_shipping_method_instance_id'] ?? null;
        if (
            ! is_scalar($packageKey)
            || '' === trim((string) $packageKey)
            || ! is_scalar($instanceId)
            || ! ctype_digit((string) $instanceId)
        ) {
            return;
        }
        try {
            $group = $this->runtimeContext->checkoutGroup();
        } catch (Throwable $exception) {
            $this->report('checkout.group_validation_failed', 'group_validation', $exception);
            return;
        }
        $fingerprint = is_array($group) ? ($group['fingerprint'] ?? null) : null;
        $metadataFingerprint = $metadata['_ydwc_group_fingerprint'] ?? null;
        if (
            ! is_string($fingerprint)
            || 1 !== preg_match('/^[a-f0-9]{64}$/', $fingerprint)
            || ! is_string($metadataFingerprint)
            || ! hash_equals($fingerprint, $metadataFingerprint)
        ) {
            return;
        }
        $pickup = $group['pickup'] ?? null;
        if (
            ! is_array($pickup)
            || (
                ! hash_equals((string) $packageKey, (string) ($pickup['package_key'] ?? ''))
                || ! hash_equals((string) $instanceId, (string) ($pickup['shipping_method_instance_id'] ?? ''))
            )
        ) {
            return;
        }
        $encoded = function_exists('wp_json_encode')
            ? wp_json_encode($group, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)
            : false;
        if (! is_string($encoded) || '' === $encoded) {
            return;
        }

        echo '<div class="ydwc-checkout-mount ydwc-checkout-group" data-ydwc-classic-group="1"'
            . ' data-ydwc-package-index="' . esc_attr((string) $packageIndex)
            . '" data-ydwc-group-json="' . esc_attr($encoded)
            . '"></div>';
    }

    /** @param object $order */
    private function persistOrder($order, bool $saveItems): void
    {
        $itemMapper = $this->itemMapper;
        if (null === $this->preparedOrderEvidence || null === $itemMapper) {
            return;
        }
        $prepared = call_user_func($this->preparedOrderEvidence, $order);
        if (! $prepared instanceof PreparedOrderEvidence) {
            throw new InvalidArgumentException('Prepared checkout order evidence is invalid.');
        }
        $records   = $prepared->getRecords();
        $aggregate = $prepared->getAggregate();
        if (([] === $records) !== (null === $aggregate)) {
            throw new InvalidArgumentException('Prepared checkout aggregate cardinality is invalid.');
        }
        /** @var array<int, array{item: object, record: array<string, mixed>, save: ?\Closure, write?: bool}> $targets */
        $targets       = [];
        $identityKeys  = [];
        $targetObjects = [];
        foreach ($records as $record) {
            if (
                ! is_array($record)
                || ! ($record['identity'] ?? null) instanceof PackageIdentity
                || ! is_string($record['fingerprint'] ?? null)
                || '' === $record['fingerprint']
                || ! ($record['evidence'] ?? null) instanceof PreparedEvidence
            ) {
                throw new InvalidArgumentException('Prepared checkout record is invalid.');
            }
            $this->validateRecordEvidence($record);
            $key = $record['identity']->toKey();
            if (isset($identityKeys[ $key ])) {
                throw new InvalidArgumentException('Prepared checkout record identity is duplicated.');
            }
            $identityKeys[ $key ] = true;
            $item                 = $itemMapper->find($order, $record['identity'], $record['fingerprint']);
            if (null === $item || ! method_exists($item, 'update_meta_data') || ! method_exists($item, 'get_meta')) {
                throw new InvalidArgumentException('The exact checkout shipping item was not found.');
            }
            $save = null;
            if ($saveItems) {
                $saveCallable = [ $item, 'save' ];
                if (! is_callable($saveCallable)) {
                    throw new InvalidArgumentException('The Store checkout shipping item cannot be persisted.');
                }
                $save = \Closure::fromCallable($saveCallable);
            }
            $objectKey = spl_object_hash($item);
            if (isset($targetObjects[ $objectKey ])) {
                throw new InvalidArgumentException('More than one package record targets the same shipping item.');
            }
            $targetObjects[ $objectKey ] = true;
            $targets[]                   = [
                'item'   => $item,
                'record' => $record,
                'save'   => $save,
            ];
        }
        $this->assertExactOrderCardinality($order, $targetObjects);
        if ([] === $targets) {
            return;
        }
        if (! $aggregate instanceof PreparedAggregateEvidence) {
            throw new InvalidArgumentException('Prepared checkout aggregate evidence is missing.');
        }
        foreach ($targets as $index => $target) {
            $targets[ $index ]['write'] = $this->validatePreparedItem(
                $target['item'],
                $target['record'],
                $aggregate,
            );
        }
        foreach ($targets as $target) {
            if ($target['write']) {
                self::writePreparedItem($target['item'], $target['record'], $aggregate);
            }
        }
        if ($saveItems) {
            foreach ($targets as $target) {
                if ($target['write']) {
                    /** @var \Closure $save */
                    $save = $target['save'];
                    $save();
                }
            }
        }
    }

    /**
     * @param mixed $orderId
     * @param mixed $postedData
     * @param object|null $order
     */
    public function cleanupClassicOrder($orderId, $postedData = null, $order = null): void
    {
        if (is_object($order)) {
            $this->cleanupOrder($order);
        }
    }
    /** @param object $order */
    public function cleanupStoreOrder($order): void
    {
        $this->cleanupOrder($order);
    }

    /** @param object $order */
    public function cleanupOrder($order): void
    {
        if (! function_exists('WC') || ! is_object($order) || ! method_exists($order, 'get_items')) {
            return;
        }
        $wc = WC();
        if (! is_object($wc) || ! isset($wc->session) || ! $wc->session instanceof \WC_Session) {
            return;
        }
        $orderEvidence = [];
        foreach ($order->get_items('shipping') as $item) {
            if (! is_object($item) || ! method_exists($item, 'get_meta')) {
                continue;
            }
            $packageKey = (string) $item->get_meta('_ydwc_package_key', true);
            $instanceId = (string) $item->get_meta('_ydwc_shipping_method_instance_id', true);
            $rateId     = (string) $item->get_meta('_ydwc_selected_rate_id', true);
            if ('' === $packageKey || '' === $instanceId || '' === $rateId) {
                continue;
            }
            $key     = (new PackageIdentity(new PackageScope($packageKey, $instanceId), $rateId))->toKey();
            $orderEvidence[ $key ] = [
                'json'   => (string) $item->get_meta(self::EVIDENCE_META, true),
                'sha256' => (string) $item->get_meta(self::EVIDENCE_HASH_META, true),
            ];
        }

        $groupPayload = $wc->session->get(WooSessionGroupSelectionStore::KEY, null);
        $wc->session->set(WooSessionGroupPreviewStore::KEY, null);
        if (! is_array($groupPayload)) {
            return;
        }
        try {
            $group = (new PreparedGroupSelectionCodec())->decode($groupPayload);
            foreach ($group->getRecords() as $record) {
                $evidence = $record['evidence'];
                $ordered  = $orderEvidence[ $evidence->packageIdentityKey() ] ?? null;
                if (
                    ! is_array($ordered)
                    || ! hash_equals($evidence->json(), $ordered['json'])
                    || ! hash_equals($evidence->sha256(), $ordered['sha256'])
                ) {
                    return;
                }
            }
            $wc->session->set(WooSessionGroupSelectionStore::KEY, null);
        } catch (\Throwable $failure) {
            $wc->session->set(WooSessionGroupSelectionStore::KEY, null);
        }
    }

    public function enqueueAssets(): void
    {
        if (
            ! function_exists('wp_enqueue_script') || ! function_exists('plugins_url') || ! defined('YDWC_PLUGIN_FILE')
        ) {
            return;
        }
        $url = plugins_url('assets/build/checkout.js', YDWC_PLUGIN_FILE);
        $styleUrl = plugins_url('assets/build/checkout.css', YDWC_PLUGIN_FILE);
        if (
            ! SafeWebUrl::isSafe($url)
            || ! SafeWebUrl::isSameOrigin($styleUrl, $url)
        ) {
            return;
        }
        $version = defined('YDWC_VERSION')
            ? (string) constant('YDWC_VERSION')
            : '1.0.0';
        $pluginFile = (string) constant('YDWC_PLUGIN_FILE');
        $assetMtimes = array_filter([
            @filemtime(dirname($pluginFile) . '/assets/build/checkout.js'),
            @filemtime(dirname($pluginFile) . '/assets/build/checkout.css'),
        ], static fn ($mtime): bool => is_int($mtime) && $mtime > 0);
        if ([] !== $assetMtimes) {
            $version .= '.' . max($assetMtimes);
        }
        $checkoutSurface = $this->checkoutSurface();
        $dependencies = [ 'wp-i18n' ];
        if ('blocks' === $checkoutSurface) {
            $dependencies = [ 'wp-i18n', 'wp-element', 'wp-plugins', 'wc-blocks-checkout' ];
        }
        wp_enqueue_script('ydwc-checkout', $url, $dependencies, $version, true);
        if (function_exists('wp_set_script_translations')) {
            wp_set_script_translations(
                'ydwc-checkout',
                'yandex-delivery-for-woocommerce',
                dirname((string) constant('YDWC_PLUGIN_FILE')) . '/languages',
            );
        }
        if (function_exists('wp_enqueue_style')) {
            wp_enqueue_style('ydwc-checkout', $styleUrl, [], $version);
        }
        if (function_exists('wp_script_add_data')) {
            wp_script_add_data('ydwc-checkout', 'type', 'module');
        }
        $runtimeContext = $this->runtimeContext;
        if (
            ! function_exists('wp_json_encode')
            || ! function_exists('wp_add_inline_script')
            || null === $runtimeContext
        ) {
            return;
        }
        $config  = [
            'schema_version'             => 1,
            'checkout_surface'           => $checkoutSurface,
            'classic_selection_endpoint' => function_exists('rest_url')
                ? rest_url('yandex-delivery/v1/checkout/classic/selection')
                : '',
            'classic_nonce'              => function_exists('wp_create_nonce') ? wp_create_nonce('wp_rest') : '',
            'pickup_search_endpoint'     => function_exists('rest_url')
                ? rest_url('yandex-delivery/v1/pickup-points/search')
                : '',
            'store_extensions_endpoint'  => function_exists('rest_url') ? rest_url('wc/store/v1/cart/extensions') : '',
            'store_nonce'                => function_exists('wp_create_nonce') ? wp_create_nonce('wc_store_api') : '',
        ];
        try {
            $config['group'] = $runtimeContext->checkoutGroup();
        } catch (Throwable $exception) {
            $this->report('checkout.asset_group_failed', 'asset_group', $exception);
            $config['group'] = null;
        }
        try {
            $mapsBrowserKey = $runtimeContext->mapsBrowserKey();
        } catch (Throwable $exception) {
            $this->report('checkout.maps_key_failed', 'maps_key', $exception);
            $mapsBrowserKey = '';
        }
        $config['maps_browser_key'] = $mapsBrowserKey;
        $config['pin_base_url'] = plugins_url('assets/images/pins', YDWC_PLUGIN_FILE);
        $encoded = wp_json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        if (! is_string($encoded) || '' === $encoded) {
            return;
        }
        if (true !== wp_add_inline_script('ydwc-checkout', 'window.ydwcCheckout = ' . $encoded . ';', 'before')) {
            return;
        }
    }

    private function checkoutSurface(): string
    {
        try {
            if (null !== $this->blockCheckoutDetector) {
                return true === call_user_func($this->blockCheckoutDetector) ? 'blocks' : 'classic';
            }
            if (! function_exists('has_block')) {
                return 'classic';
            }
            $post = null;
            if (function_exists('get_post')) {
                $post = get_post();
                if (! is_object($post)) {
                    return 'classic';
                }
            }

            return has_block('woocommerce/checkout', $post) ? 'blocks' : 'classic';
        } catch (Throwable $exception) {
            $this->report('checkout.surface_detection_failed', 'surface_detection', $exception);
            return 'classic';
        }
    }

    private function report(string $code, string $operation, Throwable $failure): void
    {
        if (null === $this->logger || $failure instanceof IncompleteCheckoutAddress) {
            return;
        }
        try {
            $this->logger->error(
                $code,
                [
                    'component'    => 'checkout',
                    'operation'    => $operation,
                    'failure_type' => get_class($failure),
                ],
            );
        } catch (Throwable $loggingFailure) {
        }
    }

    /**
     * @param mixed $tag
     * @param mixed $handle
     * @param mixed $source
     */
    public function moduleScriptTag($tag, $handle, $source = null): string
    {
        $tag    = is_string($tag) ? $tag : '';
        $source = is_string($source) ? $source : '';
        if ('ydwc-checkout' !== $handle || '' === $tag) {
            return $tag;
        }
        if ('' === $source) {
            return $tag;
        }

        return ModuleScriptTagRewriter::rewrite($tag, $source, true);
    }

    /**
     * @param object $item
     * @param array<string, mixed> $record
     */
    public static function writePreparedItem(
        $item,
        array $record,
        PreparedAggregateEvidence $aggregate
    ): void {
        $evidence  = $record['evidence'];
        $selection = $evidence->getDestination()->getSelection();
        if ($selection instanceof SelectionSnapshot) {
            $quote = $evidence->getQuote();
            self::writeItemMeta(
                $item,
                InternalShippingItemMeta::PICKUP_POINT_ID,
                $selection->getPickupPoint()->getId(),
            );
            self::writeItemMeta($item, InternalShippingItemMeta::QUOTE_REFERENCE, $quote->getQuoteId());
            self::writeItemMeta(
                $item,
                InternalShippingItemMeta::RATE_MINOR_UNITS,
                $quote->getAdjustedPrice()->getMinorUnits(),
            );
        }
        foreach (self::groupItemMetadata($aggregate, $record['identity']) as $key => $value) {
            self::writeItemMeta($item, $key, $value);
        }
        if ($aggregate->isCanonicalOwner($record['identity'])) {
            self::writeItemMeta($item, self::AGGREGATE_META, $aggregate->json());
            self::writeItemMeta($item, self::AGGREGATE_HASH_META, $aggregate->sha256());
        }
        self::writeItemMeta($item, self::EVIDENCE_META, $evidence->json());
        self::writeItemMeta($item, self::EVIDENCE_HASH_META, $evidence->sha256());
    }

    /**
     * @param object $item
     * @param array<string, mixed> $record
     */
    private function validatePreparedItem(
        $item,
        array $record,
        PreparedAggregateEvidence $aggregate
    ): bool {
        $evidence     = $record['evidence'];
        $existing     = (string) $this->readItemMeta($item, self::EVIDENCE_META);
        $existingHash = (string) $this->readItemMeta($item, self::EVIDENCE_HASH_META);
        $hasPersistedEvidence = '' !== $existing || '' !== $existingHash;
        $this->validateGroupItemMetadata(
            $item,
            $record['identity'],
            $aggregate,
            $hasPersistedEvidence,
        );
        if ($hasPersistedEvidence) {
            try {
                $current = PreparedEvidence::fromCanonical($existing, $existingHash);
            } catch (InvalidArgumentException $exception) {
                throw new InvalidArgumentException('Malformed shipping item evidence must not be overwritten.');
            }
            if (! hash_equals($current->json(), $evidence->json())) {
                throw new InvalidArgumentException('Different shipping item evidence must not be overwritten.');
            }
            $selection = $evidence->getDestination()->getSelection();
            if ($selection instanceof SelectionSnapshot) {
                $quote             = $evidence->getQuote();
                $persistedPointId  = (string) $this->readItemMeta($item, InternalShippingItemMeta::PICKUP_POINT_ID);
                $persistedQuote    = (string) $this->readItemMeta($item, InternalShippingItemMeta::QUOTE_REFERENCE);
                $persistedPrice    = (int) $this->readItemMeta($item, InternalShippingItemMeta::RATE_MINOR_UNITS);
                if (
                    ! hash_equals($selection->getPickupPoint()->getId(), $persistedPointId)
                    || ! hash_equals($quote->getQuoteId(), $persistedQuote)
                    || $quote->getAdjustedPrice()->getMinorUnits() !== $persistedPrice
                ) {
                    throw new InvalidArgumentException(
                        'Persisted pickup selection metadata differs from prepared evidence.',
                    );
                }
            }
            return false;
        }
        return true;
    }

    /** @return array<string, int|string> */
    private static function groupItemMetadata(
        PreparedAggregateEvidence $aggregate,
        PackageIdentity $identity
    ): array {
        $owner = $aggregate->isCanonicalOwner($identity);

        return [
            InternalShippingItemMeta::GROUP_FINGERPRINT        => $aggregate->getGroupFingerprint(),
            InternalShippingItemMeta::AGGREGATE_FINGERPRINT    => $aggregate->getAggregateFingerprint(),
            InternalShippingItemMeta::GROUP_LEG_COUNT          => $aggregate->getLegCount(),
            InternalShippingItemMeta::GROUP_ROLE               => $owner ? 'owner' : 'companion',
            InternalShippingItemMeta::GROUP_MODE               => $aggregate->getMode(),
            InternalShippingItemMeta::CUSTOMER_COST_ALLOCATION => $owner ? 'aggregate' : 'zero',
        ];
    }

    /** @param object $item */
    private function validateGroupItemMetadata(
        $item,
        PackageIdentity $identity,
        PreparedAggregateEvidence $aggregate,
        bool $hasPersistedEvidence
    ): void {
        foreach (self::groupItemMetadata($aggregate, $identity) as $key => $expected) {
            $current = (string) $this->readItemMeta($item, $key);
            if (
                ('' !== $current && ! hash_equals((string) $expected, $current))
                || ($hasPersistedEvidence && '' === $current)
            ) {
                throw new InvalidArgumentException(
                    'Shipping item aggregate allocation differs from prepared evidence.',
                );
            }
        }

        $aggregateJson = (string) $this->readItemMeta($item, self::AGGREGATE_META);
        $aggregateHash = (string) $this->readItemMeta($item, self::AGGREGATE_HASH_META);
        if (! $aggregate->isCanonicalOwner($identity)) {
            if ('' !== $aggregateJson || '' !== $aggregateHash) {
                throw new InvalidArgumentException('Companion shipping item must not own aggregate evidence.');
            }

            return;
        }
        if (! $hasPersistedEvidence) {
            if ('' !== $aggregateJson || '' !== $aggregateHash) {
                throw new InvalidArgumentException('Partial aggregate shipping item evidence must not be overwritten.');
            }

            return;
        }
        try {
            $persisted = PreparedAggregateEvidence::fromCanonical($aggregateJson, $aggregateHash);
        } catch (InvalidArgumentException $exception) {
            throw new InvalidArgumentException('Malformed aggregate shipping item evidence must not be overwritten.');
        }
        if (! hash_equals($aggregate->json(), $persisted->json())) {
            throw new InvalidArgumentException('Different aggregate shipping item evidence must not be overwritten.');
        }
    }

    /** @param array<string, mixed> $record */
    private function validateRecordEvidence(array $record): void
    {
        $identity  = $record['identity'];
        $evidence  = $record['evidence'];
        $quote = $evidence->getQuote();
        if (
            ! hash_equals($identity->toKey(), $quote->getPackageIdentity()->toKey())
            || ! hash_equals($record['fingerprint'], $quote->getFingerprint())
        ) {
            throw new InvalidArgumentException('Prepared checkout record differs from its canonical evidence.');
        }
    }

    /**
     * @param object $order
     * @param array<string, bool> $targets
     */
    private function assertExactOrderCardinality($order, array $targets): void
    {
        if (! is_object($order) || ! method_exists($order, 'get_items')) {
            throw new InvalidArgumentException('Checkout order shipping items are unavailable.');
        }
        $found = [];
        foreach ($order->get_items('shipping') as $item) {
            if (! is_object($item) || ! method_exists($item, 'get_meta')) {
                continue;
            }
            $rateId   = (string) $this->readItemMeta($item, '_ydwc_selected_rate_id');
            $methodId = method_exists($item, 'get_method_id') ? (string) $item->get_method_id() : '';
            if (0 !== strpos($rateId, 'yandex_delivery_') && 'yandex_delivery' !== $methodId) {
                continue;
            }
            $key = spl_object_hash($item);
            if (! isset($targets[ $key ]) || isset($found[ $key ])) {
                throw new InvalidArgumentException('Yandex shipping item cardinality differs from prepared evidence.');
            }
            $found[ $key ] = true;
        }
        if (count($found) !== count($targets)) {
            throw new InvalidArgumentException('Prepared evidence does not cover the exact Yandex shipping items.');
        }
    }

    /** @return mixed */
    private function readItemMeta(object $item, string $key)
    {
        $reader = [ $item, 'get_meta' ];
        if (! is_callable($reader)) {
            throw new InvalidArgumentException('Checkout shipping item metadata is unreadable.');
        }

        return call_user_func($reader, $key, true);
    }

    /** @param mixed $value */
    private static function writeItemMeta(object $item, string $key, $value): void
    {
        $writer = [ $item, 'update_meta_data' ];
        if (! is_callable($writer)) {
            throw new InvalidArgumentException('Checkout shipping item metadata is unwritable.');
        }
        call_user_func($writer, $key, $value);
    }

    /**
     * @param mixed $request
     * @return array<string, mixed>
     */
    private function requestData($request): array
    {
        if (! is_object($request) || ! method_exists($request, 'get_json_params')) {
            throw new InvalidArgumentException('Invalid REST request.');
        }
        $data = $request->get_json_params();
        if (! is_array($data)) {
            throw new InvalidArgumentException('Invalid REST payload.');
        }
        return $data;
    }

    /** @param mixed $request */
    private function verifyClassicNonce($request): void
    {
        if (! is_object($request) || ! method_exists($request, 'get_header') || ! function_exists('wp_verify_nonce')) {
            throw new InvalidArgumentException('Classic checkout nonce verification is unavailable.');
        }
        $nonce = $request->get_header('X-WP-Nonce');
        $nonce = is_string($nonce) ? sanitize_text_field($nonce) : '';
        if ('' === $nonce || false === wp_verify_nonce(sanitize_text_field($nonce), 'wp_rest')) {
            throw new InvalidArgumentException('Classic checkout nonce is invalid.');
        }
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function strictMutation(array $data): array
    {
        $required = [
            'schema_version',
            'operation',
            'package_key',
            'shipping_method_instance_id',
            'selected_rate_id',
            'group_revision',
            'request_revision',
        ];
        $allowed  = array_merge($required, [ 'pickup_point_id', 'preview_reference' ]);
        $encoded  = json_encode($data);
        $keys = array_keys($data);
        if (
            ! is_string($encoded)
            || self::MAX_MUTATION_BYTES < strlen($encoded)
            || array_diff($required, $keys)
            || array_diff($keys, $allowed)
            || 1 !== ($data['schema_version'] ?? null)
            || ! in_array($data['operation'] ?? null, [ 'estimate', 'preview', 'select', 'read', 'reset' ], true)
        ) {
            throw new InvalidArgumentException('Checkout mutation is invalid.');
        }
        foreach ([ 'package_key', 'shipping_method_instance_id', 'selected_rate_id' ] as $key) {
            if (! isset($data[ $key ]) || ! $this->boundedIdentity($data[ $key ])) {
                throw new InvalidArgumentException('Checkout mutation is invalid.');
            }
        }
        if (
            ! is_string($data['group_revision'])
            || 1 !== preg_match('/^[a-f0-9]{64}$/', $data['group_revision'])
            || ! is_int($data['request_revision'])
            || 1 > $data['request_revision']
        ) {
            throw new InvalidArgumentException('Checkout mutation revision is invalid.');
        }
        if (in_array($data['operation'], [ 'estimate', 'preview', 'select' ], true)) {
            if (! isset($data['pickup_point_id']) || ! $this->boundedIdentity($data['pickup_point_id'])) {
                throw new InvalidArgumentException('A pickup point is required.');
            }
        } elseif (array_key_exists('pickup_point_id', $data)) {
            throw new InvalidArgumentException('Pickup point is only accepted for preview or select.');
        }
        if (array_key_exists('preview_reference', $data)) {
            if (
                'select' !== $data['operation']
                || ! is_string($data['preview_reference'])
                || 1 !== preg_match('/^[a-f0-9]{64}$/', $data['preview_reference'])
            ) {
                throw new InvalidArgumentException('Checkout preview reference is invalid.');
            }
        }
        return $data;
    }

    /** @param mixed $value */
    private function boundedIdentity($value): bool
    {
        return is_string($value) && '' !== trim($value) && self::MAX_IDENTITY_LENGTH >= strlen($value);
    }

    /** @return array{cart_token:?string, nonce:?string} */
    private function storeCredentials(): array
    {
        $cartToken = $this->header([ 'HTTP_CART_TOKEN' ]);
        $nonce     = $this->header([ 'HTTP_NONCE' ]);
        if (null === $nonce) {
            throw new InvalidArgumentException('Every Store API mutation requires a nonce.');
        }
        return [
            'cart_token' => $cartToken,
            'nonce'      => $nonce,
        ];
    }

    /** @param string[] $keys */
    private function header(array $keys): ?string
    {
        foreach ($keys as $key) {
            $value = isset($_SERVER[$key]) ? sanitize_text_field(wp_unslash($_SERVER[$key])) : null;
            if (is_string($value) && '' !== trim($value)) {
                return trim($value);
            }
        }
        return null;
    }

    /**
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function safeResponse(array $result): array
    {
        $keys = [
            'schema_version',
            'operation',
            'package_key',
            'shipping_method_instance_id',
            'selected_rate_id',
            'group_revision',
            'request_revision',
            'selection',
        ];
        $allowed = array_merge($keys, [ 'quote_revalidated', 'aggregate_quote', 'quote_preview' ]);
        if (
            array_diff($keys, array_keys($result))
            || array_diff(array_keys($result), $allowed)
            || 1 !== ($result['schema_version'] ?? null)
            || ! in_array($result['operation'] ?? null, [ 'estimate', 'preview', 'select', 'read', 'reset' ], true)
        ) {
            throw new InvalidArgumentException('Checkout response shape is unsafe.');
        }
        foreach ([ 'package_key', 'shipping_method_instance_id', 'selected_rate_id' ] as $key) {
            if (! is_string($result[ $key ] ?? null) || '' === trim($result[ $key ])) {
                throw new InvalidArgumentException('Checkout response identity is unsafe.');
            }
        }
        if (
            ! is_string($result['group_revision'] ?? null)
            || 1 !== preg_match('/^[a-f0-9]{64}$/', $result['group_revision'])
            || ! is_int($result['request_revision'] ?? null)
            || 1 > $result['request_revision']
        ) {
            throw new InvalidArgumentException('Checkout response revision is unsafe.');
        }
        if (null !== $result['selection']) {
            $selection = $result['selection'];
            if (
                ! is_array($selection)
                || [ 'pickup_point_id', 'pickup_point' ] !== array_keys($selection)
                || ! is_string($selection['pickup_point_id'])
                || '' === trim($selection['pickup_point_id'])
                || ! PickupPointPublicView::isSafe($selection['pickup_point'])
                || ! hash_equals($selection['pickup_point_id'], $selection['pickup_point']['id'])
            ) {
                throw new InvalidArgumentException('Checkout response selection is unsafe.');
            }
        }
        if (array_key_exists('quote_revalidated', $result) && ! is_bool($result['quote_revalidated'])) {
            throw new InvalidArgumentException('Checkout response revalidation state is unsafe.');
        }
        if (array_key_exists('aggregate_quote', $result)) {
            $aggregate = $result['aggregate_quote'];
            if (
                ! is_array($aggregate)
                || [
                    'fingerprint',
                    'group_fingerprint',
                    'leg_count',
                    'adjusted_price_minor_units',
                    'estimated_delivery_days',
                ] !== array_keys($aggregate)
                || ! is_string($aggregate['fingerprint'])
                || 1 !== preg_match('/^[a-f0-9]{64}$/', $aggregate['fingerprint'])
                || ! is_string($aggregate['group_fingerprint'])
                || 1 !== preg_match('/^[a-f0-9]{64}$/', $aggregate['group_fingerprint'])
                || ! is_int($aggregate['leg_count'])
                || 1 > $aggregate['leg_count']
                || ! is_int($aggregate['adjusted_price_minor_units'])
                || 0 > $aggregate['adjusted_price_minor_units']
                || (
                    null !== $aggregate['estimated_delivery_days']
                    && (! is_int($aggregate['estimated_delivery_days']) || 0 > $aggregate['estimated_delivery_days'])
                )
            ) {
                throw new InvalidArgumentException('Checkout aggregate quote response is unsafe.');
            }
        }
        if (array_key_exists('quote_preview', $result)) {
            $preview = $result['quote_preview'];
            if (
                ! in_array($result['operation'], ['estimate', 'preview'], true)
                || ! is_array($preview)
                || [ 'preview_reference', 'pickup_point_id', 'price_label', 'eta_label' ] !== array_keys($preview)
                || ! is_string($preview['preview_reference'])
                || 1 !== preg_match('/^[a-f0-9]{64}$/', $preview['preview_reference'])
                || ! $this->boundedIdentity($preview['pickup_point_id'])
                || ! is_string($preview['price_label'])
                || '' === trim($preview['price_label'])
                || ! is_string($preview['eta_label'])
                || '' === trim($preview['eta_label'])
            ) {
                throw new InvalidArgumentException('Checkout quote preview response is unsafe.');
            }
        }
        return $result;
    }

    /**
     * @param array<string, mixed> $body
     * @return mixed
     */
    private function response(array $body, int $status)
    {
        return class_exists('\\WP_REST_Response') ? new \WP_REST_Response($body, $status) : [
            'status' => $status,
            'body'   => $body,
        ];
    }
}
