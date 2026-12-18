<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Composition\Checkout;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Application\Selection\PickupGroupPaymentPolicy;
use Yandex\Delivery\WooCommerce\Application\Selection\PickupGroupSelectionUseCase;
use Yandex\Delivery\WooCommerce\Application\Selection\SelectionException;
use Yandex\Delivery\WooCommerce\Checkout\Package\Input\IncompleteCheckoutAddress;
use Yandex\Delivery\WooCommerce\Checkout\Point\Endpoint\PickupPointController;
use Yandex\Delivery\WooCommerce\Checkout\Point\Endpoint\PickupPointRestRoute;
use Yandex\Delivery\WooCommerce\Checkout\Point\Endpoint\PickupPointPublicView;
use Yandex\Delivery\WooCommerce\Checkout\Point\Endpoint\PickupGroupSearchIdentity;
use Yandex\Delivery\WooCommerce\Checkout\DeliveryGroup\AggregateQuotePolicy;
use Yandex\Delivery\WooCommerce\Checkout\DeliveryGroup\DeliveryMode;
use Yandex\Delivery\WooCommerce\Checkout\Policy\PaymentMethodMapping;
use Yandex\Delivery\WooCommerce\Checkout\Security\GuardedCheckoutContext;
use Yandex\Delivery\WooCommerce\Checkout\Security\CheckoutSessionGuard;
use Yandex\Delivery\WooCommerce\Checkout\Security\CheckoutTrustException;
use Yandex\Delivery\WooCommerce\Domain\Dto\PickupPoint\PickupPointSearchQuery;
use Yandex\Delivery\WooCommerce\Domain\Dto\QuoteSnapshot;
use Yandex\Delivery\WooCommerce\Domain\Dto\SelectionSnapshot;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\PackageIdentity;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\PackageScope;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Session\PreparedGroupSelectionCodec;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Session\WooSessionGroupPreviewStore;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Session\WooSessionGroupSelectionStore;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Shipping\RateIds;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Concurrency\WooCommerceRequestCounter;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Concurrency\SharedCallbackLock;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\SystemClock;
use Yandex\Delivery\WooCommerce\Module\Checkout\PreparedEvidence;
use Yandex\Delivery\WooCommerce\Module\Checkout\PreparedDestination;
use Yandex\Delivery\WooCommerce\Module\Checkout\PreparedGroupSelection;
use Yandex\Delivery\WooCommerce\Module\Checkout\PreparedOrderEvidence;
use Yandex\Delivery\WooCommerce\Module\Checkout\CheckoutRuntimeContext;
use Yandex\Delivery\WooCommerce\Security\RateLimit\PublicRequestLimiter;
use Yandex\Delivery\WooCommerce\Ports\ErrorLogger;

/** One guarded mutation pipeline shared by Classic and native Store API transports. */
final class WordPressSelectionMutation implements CheckoutRuntimeContext
{
    private const PICKUP_SEARCH_REQUESTS_PER_MINUTE = 60;

    /** @var callable|null */
    private $runtimeFactory;
    /** @var ErrorLogger|null */
    private $logger;
    /** @var PickupGroupSearchIdentity|null */
    private $pickupSearchIdentities;
    /** @var CheckoutSessionGuard|null */
    private $checkoutGuard;
    /** @var SharedCallbackLock|null */
    private $mutationLock;

    /** @param callable|null $runtimeFactory Returns a request-scoped WordPressCheckoutRuntime. */
    public function __construct(
        ?callable $runtimeFactory = null,
        ?ErrorLogger $logger = null,
        ?PickupGroupSearchIdentity $pickupSearchIdentities = null,
        ?CheckoutSessionGuard $checkoutGuard = null,
        ?SharedCallbackLock $mutationLock = null
    ) {
        $this->runtimeFactory          = $runtimeFactory;
        $this->logger                 = $logger;
        $this->pickupSearchIdentities = $pickupSearchIdentities;
        $this->checkoutGuard          = $checkoutGuard;
        $this->mutationLock           = $mutationLock;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function __invoke(array $data, GuardedCheckoutContext $checkout): array
    {
        $runtime  = $this->runtime();
        $session  = $this->session();
        $clock    = new SystemClock();
        $store    = $this->groupSelectionStore($session, $clock);
        $previews = $this->groupPreviewStore($session, $clock);
        $identity = new PackageIdentity(
            new PackageScope($data['package_key'], $data['shipping_method_instance_id']),
            $data['selected_rate_id'],
        );
        $runtime->claimSelectionTarget($identity);
        $context = $runtime->resolve($checkout);
        if (
            ! $context->isFor($checkout)
            || ! hash_equals($identity->toKey(), $context->getPackageIdentity()->toKey())
        ) {
            throw new SelectionException('The requested package does not belong to this checkout session.');
        }
        if ('estimate' !== $data['operation'] && DeliveryMode::PICKUP !== $runtime->currentDeliveryMode()) {
            throw new SelectionException('Select the native Yandex pickup rate before choosing a pickup point.');
        }
        $group = $runtime->pickupDeliveryGroup();
        if (! hash_equals($group->getFingerprint(), $data['group_revision'])) {
            throw new SelectionException('The checkout delivery group revision is stale.');
        }
        try {
            return (new CheckoutGroupMutationCoordinator($session, $this->mutationLock))->run(
                $group->getFingerprint(),
                $data['request_revision'],
                $checkout->getBindingHash(),
                function () use ($runtime, $session, $clock, $store, $previews, $identity, $group, $data): array {
                    return $this->executeMutation(
                        $runtime,
                        $session,
                        $clock,
                        $store,
                        $previews,
                        $identity,
                        $group,
                        $data,
                    );
                },
            );
        } catch (\Throwable $exception) {
            $this->report(
                'checkout.selection_failed',
                'selection',
                $exception,
                [
                    'leg_count'   => $group->getLegCount(),
                    'correlation' => substr(hash('sha256', $group->getFingerprint()), 0, 32),
                ],
            );
            throw $exception;
        }
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function executeMutation(
        WordPressCheckoutRuntime $runtime,
        \WC_Session $session,
        SystemClock $clock,
        WooSessionGroupSelectionStore $store,
        WooSessionGroupPreviewStore $previews,
        PackageIdentity $identity,
        \Yandex\Delivery\WooCommerce\Checkout\DeliveryGroup\CustomerDeliveryGroup $group,
        array $data
    ): array {
        $selection        = null;
        $aggregate        = null;
        $quotePreview     = null;
        $quoteRevalidated = false;
        try {
            if ('estimate' === $data['operation']) {
                $selected = $store->get($group);
                if (null === $selected || DeliveryMode::PICKUP !== $selected->getMode()) {
                    [$prepared, $positions] = self::prepareGroupSelection($runtime, $data['pickup_point_id'], $clock);
                    (
                        new WooSessionGroupPreviewStore($session, $clock, new PreparedGroupSelectionCodec(), true)
                    )->save($prepared);
                    foreach (array_keys($positions) as $position) {
                        $this->invalidateClaimedShippingCache($session, $position);
                    }
                    $quotePreview = $this->previewResponse($prepared);
                }
            } elseif ('preview' === $data['operation']) {
                [ $prepared ] = self::prepareGroupSelection($runtime, $data['pickup_point_id'], $clock);
                $previews->save($prepared);
                $aggregate = $this->aggregateResponse($prepared);
                $quotePreview = $this->previewResponse($prepared);
            } elseif ('select' === $data['operation']) {
                $prepared = null;
                if (isset($data['preview_reference'])) {
                    $prepared = $previews->get($group);
                    $point = null === $prepared ? null : $prepared->getPickupPoint();
                    if (
                        null === $prepared
                        || null === $point
                        || ! hash_equals($data['pickup_point_id'], $point->getId())
                        || ! hash_equals($data['preview_reference'], $prepared->getAggregateFingerprint())
                    ) {
                        throw new SelectionException('The pickup quote preview is missing or stale.');
                    }
                    $prepared->assertPaymentContext($runtime->pickupPaymentContextFingerprint());
                    $positions = $this->positionsForPreparedSelection($runtime, $prepared);
                } else {
                    [ $prepared, $positions ] = self::prepareGroupSelection(
                        $runtime,
                        $data['pickup_point_id'],
                        $clock,
                    );
                }
                $selection = $prepared->getSelection($identity);
                $store->save($prepared);
                $previews->remove();
                foreach (array_keys($positions) as $position) {
                    $this->invalidateClaimedShippingCache($session, $position);
                }
                $aggregate = $this->aggregateResponse($prepared);
            } elseif ('read' === $data['operation']) {
                $candidate = $store->getIncludingExpired($group);
                if (null !== $candidate) {
                    if (DeliveryMode::COURIER === $candidate->getMode()) {
                        try {
                            $current   = $runtime->preparedGroupSelection(DeliveryMode::COURIER);
                            $aggregate = $this->aggregateResponse($current);
                        } catch (\Throwable $stale) {
                            $store->remove();
                        }
                    } else {
                        try {
                            $current   = $runtime->preparedPickupGroupSelection();
                            $selection = $current->getSelection($identity);
                            $aggregate = $this->aggregateResponse($current);
                        } catch (\Throwable $stale) {
                            $store->remove();
                            $candidatePoint = $candidate->getPickupPoint();
                            if (null === $candidatePoint) {
                                throw new SelectionException(
                                    'The stored pickup group has no point candidate.',
                                    0,
                                    $stale,
                                );
                            }
                            [ $prepared, $positions ] = self::prepareGroupSelection(
                                $runtime,
                                $candidatePoint->getId(),
                                $clock,
                            );
                            $selection = $prepared->getSelection($identity);
                            $store->save($prepared);
                            foreach (array_keys($positions) as $position) {
                                $this->invalidateClaimedShippingCache($session, $position);
                            }
                            $aggregate        = $this->aggregateResponse($prepared);
                            $quoteRevalidated = true;
                        }
                    }
                }
            } else {
                // Clearing an exact point never selects a different Woo rate.
                // chosen_shipping_methods is the only delivery-mode authority.
                $store->remove();
                $previews->remove();
            }
        } catch (\Throwable $exception) {
            if ('read' === $data['operation']) {
                $store->remove();
            }
            throw $exception;
        }

        $response = [
            'schema_version'              => 1,
            'operation'                   => $data['operation'],
            'package_key'                 => $identity->getScope()->getPackageKey(),
            'shipping_method_instance_id' => $identity->getScope()->getShippingMethodInstanceId(),
            'selected_rate_id'            => $identity->getSelectedRateId(),
            'group_revision'              => $group->getFingerprint(),
            'request_revision'            => $data['request_revision'],
            'selection'                   => null === $selection ? null : [
                'pickup_point_id' => $selection->getPickupPoint()->getId(),
                'pickup_point'    => PickupPointPublicView::fromPoint($selection->getPickupPoint()),
            ],
            'quote_revalidated'            => $quoteRevalidated,
        ];
        if (null !== $aggregate) {
            $response['aggregate_quote'] = $aggregate;
        }
        if (null !== $quotePreview) {
            $response['quote_preview'] = $quotePreview;
        }

        return $response;
    }

    public function registerPickupSearch(): void
    {
        $runtime = $this->runtime();
        $limiter = new PublicRequestLimiter(
            new WooCommerceRequestCounter(),
            new SystemClock(),
            self::PICKUP_SEARCH_REQUESTS_PER_MINUTE,
        );
        $route   = new PickupPointRestRoute(
            new PickupPointController($runtime, $limiter),
            null,
            null,
            function (
                $request,
                string $opaqueIdentity,
                PickupPointSearchQuery $query
            ) use ($runtime): PickupPointSearchQuery {
                return $this->authorizePickupSearchWithRuntime($runtime, $request, $opaqueIdentity, $query);
            },
        );
        $route->register();
    }

    /** @param mixed $request */
    public function authorizePickupSearch(
        $request,
        string $opaqueIdentity,
        PickupPointSearchQuery $query
    ): PickupPointSearchQuery {
        return $this->authorizePickupSearchWithRuntime(
            $this->runtime(),
            $request,
            $opaqueIdentity,
            $query,
        );
    }

    /**
     * @param array<string, mixed> $package
     * @return array<string, mixed>
     */
    public function prepareShippingPackage(array $package, int $instanceId): array
    {
        // CheckoutModule owns the fallback and records a preparation failure once.
        return $this->runtime()->prepareShippingPackage($package, $instanceId);
    }

    /** Changes Woo's shipping cache key when customer payment context changes. */
    public function shippingRateCacheContext(): string
    {
        return $this->runtime()->pickupPaymentContextFingerprint();
    }

    /**
     * @param mixed $data
     * @param object $errors
     */
    public function validateClassicCheckout($data, $errors): void
    {
        try {
            $this->preparedOrderEvidence(null);
        } catch (\Throwable $exception) {
            $this->report('checkout.validation_failed', 'classic_validation', $exception);
            if (is_object($errors) && method_exists($errors, 'add')) {
                $errors->add(
                    'yandex_delivery_evidence',
                    __(
                        'Refresh Yandex Delivery and confirm your delivery option before placing the order.',
                        'yandex-delivery-for-woocommerce',
                    ),
                );
            }
        }
    }

    /**
     * Captures one aggregate snapshot together with every exact leg record.
     *
     * @param object|null $order
     */
    public function preparedOrderEvidence($order): PreparedOrderEvidence
    {
        $runtime = $this->runtime();
        try {
            $active = $runtime->activeIdentities();
        } catch (\Throwable $failure) {
            $this->groupSelectionStore()->remove();
            throw $failure;
        }
        $records = [];
        if ([] === $active) {
            $this->groupSelectionStore()->remove();

            return PreparedOrderEvidence::empty();
        }

        $mode = 0 === strpos($active[0]->getSelectedRateId(), 'yandex_delivery_pickup:')
            ? 'pickup'
            : 'courier';
        foreach ($active as $identity) {
            $identityMode = 0 === strpos($identity->getSelectedRateId(), 'yandex_delivery_pickup:')
                ? 'pickup'
                : 'courier';
            if (! hash_equals($mode, $identityMode)) {
                throw new InvalidArgumentException('Every Yandex Delivery leg must use one common mode.');
            }
        }
        try {
            foreach ($active as $identity) {
                $runtime->assertSelectedRateMaterialized($identity);
            }
            $groupSelection = $runtime->preparedGroupSelection($mode);
        } catch (\Throwable $failure) {
            $this->groupSelectionStore()->remove();
            throw $failure;
        }
        foreach ($active as $identity) {
            try {
                $runtime->claim($identity);
                $selection = $groupSelection->getSelection($identity);
                if ('pickup' === $mode && null === $selection) {
                    throw new InvalidArgumentException('Required pickup selection is missing.');
                }
                if ('courier' === $mode && null !== $selection) {
                    throw new InvalidArgumentException('Courier group cannot contain pickup selection.');
                }
                $evidence = $groupSelection->getEvidence($identity);
                if (
                    is_object($order)
                    && method_exists($order, 'get_payment_method')
                    && ($evidence->getPaymentGatewayId() ?? '') !== trim((string) $order->get_payment_method())
                ) {
                    throw new InvalidArgumentException('Order payment method differs from the delivery selection.');
                }
                $parts = $runtime->packageEvidence($identity, $selection);
            } catch (\Throwable $exception) {
                $this->groupSelectionStore()->remove();
                throw $exception;
            }
            $records[] = [
                'identity'    => $identity,
                'fingerprint' => $parts['quote']->getFingerprint(),
                'evidence'    => $evidence,
            ];
        }

        if (count($records) !== count($active)) {
            throw new InvalidArgumentException('Prepared checkout package cardinality is invalid.');
        }

        $ownerScope = $runtime->deliveryGroup()->getCanonicalOwner()->getScope()->toKey();
        $owner      = null;
        foreach ($records as $record) {
            if (hash_equals($ownerScope, $record['identity']->getScope()->toKey())) {
                $owner = $record['identity'];
                break;
            }
        }
        if (! $owner instanceof PackageIdentity) {
            throw new InvalidArgumentException('Prepared checkout aggregate owner is missing.');
        }

        return PreparedOrderEvidence::fromGroup($groupSelection, $owner, $records);
    }

    public function hasYandexDeliveryGroup(): bool
    {
        return $this->runtime()->hasYandexDeliveryGroup();
    }

    /**
     * Woo 7.3 does not copy the Store API payment method into the Woo session.
     * Requote the existing exact choice before Woo copies cart totals to its
     * draft order. Never accept a browser price or silently change the point.
     *
     * @param mixed $gatewayId
     */
    public function prepareStorePayment($gatewayId, GuardedCheckoutContext $checkout): void
    {
        $runtime = $this->runtime();
        if (! $runtime->hasYandexDeliveryGroup()) {
            return;
        }
        $wc = function_exists('WC') ? WC() : null;
        if (
            ! is_object($wc)
            || ! isset($wc->cart)
            || ! is_object($wc->cart)
            || ! method_exists($wc->cart, 'calculate_totals')
        ) {
            throw new InvalidArgumentException('The Store API cart is unavailable.');
        }
        $needsPayment = ! method_exists($wc->cart, 'needs_payment') || $wc->cart->needs_payment();
        if (! $needsPayment && null === $gatewayId) {
            $gatewayId = '';
        }
        $registry = is_object($wc) && method_exists($wc, 'payment_gateways') ? $wc->payment_gateways() : null;
        $available = is_object($registry) && method_exists($registry, 'get_available_payment_gateways')
            ? $registry->get_available_payment_gateways()
            : [];
        if (
            ! is_string($gatewayId)
            || (($needsPayment || '' !== $gatewayId) && (
                ! PaymentMethodMapping::isValidGatewayId($gatewayId)
                || ! is_array($available)
                || ! isset($available[$gatewayId])
            ))
        ) {
            throw new InvalidArgumentException('The Store API payment gateway is unavailable.');
        }
        $session = $this->session();
        if ($gatewayId === $session->get('chosen_payment_method', '')) {
            return;
        }
        $group = $runtime->deliveryGroup();
        $store = $this->groupSelectionStore();
        $previous = $store->get($group);
        if (null === $previous || $previous->getMode() !== $runtime->currentDeliveryMode()) {
            throw new InvalidArgumentException('A current delivery choice is required before changing payment.');
        }
        $chosenRates = $session->get('chosen_shipping_methods', []);
        if (! is_array($chosenRates)) {
            throw new InvalidArgumentException('The current shipping methods are unavailable.');
        }
        // Payment can affect any rate in this cart, not only the aggregate owner.
        $positions = array_keys($chosenRates);
        $revision = max(1, (int) floor(microtime(true) * 1000000));
        $changed = (new CheckoutGroupMutationCoordinator($session, $this->mutationLock))->run(
            $group->getFingerprint(),
            $revision,
            $checkout->getBindingHash(),
            function () use ($gatewayId, $session, $store, $previous, $positions, $wc): bool {
                $session->set('chosen_payment_method', $gatewayId);
                try {
                    $runtime = $this->runtime();
                    if (DeliveryMode::PICKUP === $previous->getMode()) {
                        $point = $previous->getPickupPoint();
                        if (null === $point) {
                            throw new InvalidArgumentException('The prepared pickup point is missing.');
                        }
                        [$prepared] = self::prepareGroupSelection($runtime, $point->getId(), new SystemClock());
                    } else {
                        $prepared = $runtime->quoteCourierGroup($runtime->deliveryGroup());
                    }
                    $store->save($prepared);
                    $this->groupPreviewStore()->remove();
                    foreach ($positions as $position) {
                        $this->invalidateClaimedShippingCache($session, $position);
                    }
                    $wc->cart->calculate_totals();
                } catch (\Throwable $failure) {
                    $store->remove();
                    throw $failure;
                }

                return ! $previous->getTotalPrice()->equals($prepared->getTotalPrice())
                    || $previous->getEstimatedDeliveryDays() !== $prepared->getEstimatedDeliveryDays();
            },
        );
        if ($changed) {
            // Keep the newly calculated cart, but require the customer to see
            // and confirm its changed price/ETA on a subsequent submission.
            throw new InvalidArgumentException('Delivery terms changed after selecting the payment gateway.');
        }
    }

    /**
     * One server-owned public checkout projection for all current Yandex legs.
     * Package/source membership and aggregate arithmetic never enter browser
     * authority; only the canonical pickup owner is exposed as a mutation target.
     *
     * @return array<string, mixed>|null
     */
    public function checkoutGroup(): ?array
    {
        $runtime = $this->runtime();
        if (! $runtime->hasYandexDeliveryGroup()) {
            return null;
        }

        $group = $runtime->deliveryGroup();
        $selectedMode = $runtime->currentDeliveryMode();
        if (! $group->getAvailability()->isAvailable($selectedMode)) {
            throw new InvalidArgumentException('Checkout group selected mode is unavailable.');
        }

        $selection = null;
        try {
            $selection = $runtime->preparedGroupSelection($selectedMode);
        } catch (\Throwable $missing) {
            if (
                DeliveryMode::COURIER === $selectedMode
                && $runtime->isCourierGroupAddressReady($group)
            ) {
                $selection = $runtime->quoteCourierGroup();
            }
        }

        $shipments = [];
        foreach ($group->getLegs() as $index => $leg) {
            $shipments[] = $runtime->checkoutGroupLegDetails(
                $leg->getScope(),
                $index + 1,
                $group->getLegCount(),
            );
        }

        $pickup = null;
        if (
            $group->getAvailability()->isPickupAvailable()
            && null !== $this->pickupSearchIdentities
        ) {
            if (null === $this->pickupSearchIdentities) {
                throw new InvalidArgumentException('Pickup search identity composition is unavailable.');
            }
            $owner       = $group->getCanonicalOwner();
            $ownerScope  = $owner->getScope();
            $ownerTarget = new PackageIdentity(
                $ownerScope,
                RateIds::pickupRateId((int) $ownerScope->getShippingMethodInstanceId()),
            );
            $features = $runtime->checkoutPackageFeatures($ownerTarget);
            foreach ($group->getLegs() as $leg) {
                $legScope = $leg->getScope();
                $legTarget = new PackageIdentity(
                    $legScope,
                    RateIds::pickupRateId((int) $legScope->getShippingMethodInstanceId()),
                );
                $legFeatures = $runtime->checkoutPackageFeatures($legTarget);
                $features['map_enabled'] = $features['map_enabled'] && $legFeatures['map_enabled'];
                $features['pickup_filters_enabled'] = $features['pickup_filters_enabled']
                    && $legFeatures['pickup_filters_enabled'];
            }
            $pickup = [
                'package_key'                 => $ownerScope->getPackageKey(),
                'shipping_method_instance_id' => $ownerScope->getShippingMethodInstanceId(),
                'selected_rate_id'            => $ownerTarget->getSelectedRateId(),
                'pickup_search_identity'      => $this->pickupSearchIdentities->issue($group),
                'package_label'               => sprintf(
                    /* translators: %d: number of physical shipments. */
                    _nx(
                        '%d shipment',
                        '%d shipments',
                        $group->getLegCount(),
                        'checkout delivery legs',
                        'yandex-delivery-for-woocommerce',
                    ),
                    $group->getLegCount(),
                ),
                'map_enabled'                 => $features['map_enabled'],
                'pickup_filters_enabled'      => $features['pickup_filters_enabled'],
            ];
        }

        return [
            'fingerprint' => $group->getFingerprint(),
            'leg_count'   => $group->getLegCount(),
            'aggregate'   => $selection instanceof PreparedGroupSelection
                ? $this->aggregateView($selection)
                : null,
            'pickup'      => DeliveryMode::PICKUP === $selectedMode ? $pickup : null,
            'pickup_estimate' => null !== $runtime->pickupEstimate($group)
                || (DeliveryMode::PICKUP === $selectedMode && null !== $selection) ? null : $pickup,
            'shipments'   => $shipments,
        ];
    }

    public function mapsBrowserKey(): string
    {
        return $this->runtime()->mapsBrowserKey();
    }

    /** @param mixed $request */
    private function authorizePickupSearchWithRuntime(
        WordPressCheckoutRuntime $runtime,
        $request,
        string $opaqueIdentity,
        PickupPointSearchQuery $query
    ): PickupPointSearchQuery {
        $this->guardPickupSearchRequest($request);
        if (null === $this->pickupSearchIdentities) {
            throw new InvalidArgumentException('Pickup search identity composition is unavailable.');
        }
        $group = $this->pickupSearchIdentities->resolve(
            $opaqueIdentity,
            $runtime->pickupDeliveryGroup(),
        );
        $payments = new PickupGroupPaymentPolicy();
        $decision = $payments->decide($group, $runtime);

        return $query->withPaymentMethod($payments->searchMethod($decision));
    }

    /** @param mixed $request */
    private function guardPickupSearchRequest($request): GuardedCheckoutContext
    {
        if (null === $this->checkoutGuard || ! is_object($request) || ! method_exists($request, 'get_header')) {
            throw new CheckoutTrustException('Pickup search checkout guard is unavailable.');
        }
        $classicNonce = sanitize_text_field((string) $request->get_header('X-WP-Nonce'));
        $storeNonce = sanitize_text_field((string) $request->get_header('Nonce'));
        $alternateStoreNonce = sanitize_text_field((string) $request->get_header('X-WC-Store-API-Nonce'));
        $cartToken    = trim((string) $request->get_header('Cart-Token'));
        if ('' !== $storeNonce && '' !== $alternateStoreNonce) {
            throw new CheckoutTrustException('Store pickup search credentials are ambiguous.');
        }
        $storeNonce = '' === $storeNonce ? $alternateStoreNonce : $storeNonce;
        if ('' !== $classicNonce) {
            if ('' !== $storeNonce) {
                if (
                    ! function_exists('wp_verify_nonce')
                    || false === wp_verify_nonce(sanitize_text_field($classicNonce), 'wp_rest')
                ) {
                    throw new CheckoutTrustException('Store pickup search REST credentials are invalid.');
                }

                return $this->checkoutGuard->guardStoreApi('' === $cartToken ? null : $cartToken, $storeNonce);
            }
            if (
                '' !== $cartToken
                || ! function_exists('wp_verify_nonce')
                || false === wp_verify_nonce(sanitize_text_field($classicNonce), 'wp_rest')
            ) {
                throw new CheckoutTrustException('Classic pickup search credentials are invalid.');
            }

            return $this->checkoutGuard->guardClassic();
        }
        if ('' === $storeNonce) {
            throw new CheckoutTrustException('Store pickup search credentials are invalid.');
        }

        return $this->checkoutGuard->guardStoreApi('' === $cartToken ? null : $cartToken, $storeNonce);
    }

    /**
     * @return array{PreparedGroupSelection, array<int|string, string>}
     */
    public static function prepareGroupSelection(
        WordPressCheckoutRuntime $runtime,
        string $pickupPointId,
        SystemClock $clock
    ): array {
        $result = (new PickupGroupSelectionUseCase(
            $runtime,
            $runtime,
            $runtime,
            new PickupGroupPaymentPolicy(),
            new AggregateQuotePolicy(),
            $clock,
        ))->select($runtime->pickupDeliveryGroup(), $pickupPointId);
        $evidences = [];
        $positions = [];
        foreach ($result->getAggregateQuote()->getLegOffers() as $offer) {
            $quote        = $offer->getQuote();
            $legIdentity  = $quote->getPackageIdentity();
            $legSelection = new SelectionSnapshot(
                $legIdentity,
                $result->getPickupPoint(),
                $quote->getQuoteId(),
                $quote->getFingerprint(),
                $quote->getExpiresAt(),
            );
            $runtime->claimSelectionTarget($legIdentity);
            $evidences[] = self::preparedEvidence($runtime, $legIdentity, $legSelection);
            $positions[ $runtime->claimedPackagePosition() ] = $legIdentity->getSelectedRateId();
        }
        if (count($evidences) !== $result->getAggregateQuote()->getLegCount()) {
            throw new SelectionException('The prepared pickup group is incomplete.');
        }

        return [
            PreparedGroupSelection::fromAggregate(
                $result->getAggregateQuote(),
                $result->getPickupPoint(),
                $evidences,
                $runtime->pickupPaymentContextFingerprint(),
            ),
            $positions,
        ];
    }

    /** @return array<string, int|string|null> */
    private function aggregateResponse(PreparedGroupSelection $selection): array
    {
        return [
            'fingerprint'                => $selection->getAggregateFingerprint(),
            'group_fingerprint'          => $selection->getGroupFingerprint(),
            'leg_count'                  => $selection->getLegCount(),
            'adjusted_price_minor_units' => $selection->getTotalPrice()->getMinorUnits(),
            'estimated_delivery_days'    => $selection->getEstimatedDeliveryDays(),
        ];
    }

    /** @return array<string, string> */
    private function previewResponse(PreparedGroupSelection $preview): array
    {
        $point = $preview->getPickupPoint();
        if (null === $point) {
            throw new SelectionException('The pickup quote preview has no point.');
        }
        $days = $preview->getEstimatedDeliveryDays();

        return [
            'preview_reference' => $preview->getAggregateFingerprint(),
            'pickup_point_id'   => $point->getId(),
            'price_label'       => self::priceLabel($preview->getTotalPrice()->getMinorUnits()),
            'eta_label'         => is_int($days)
                ? sprintf(
                    /* translators: %d: estimated number of delivery days. */
                    _n('%d day', '%d days', $days, 'yandex-delivery-for-woocommerce'),
                    $days,
                )
                : __('Delivery time to be confirmed', 'yandex-delivery-for-woocommerce'),
        ];
    }

    /** @return array<int|string, string> */
    private function positionsForPreparedSelection(
        WordPressCheckoutRuntime $runtime,
        PreparedGroupSelection $selection
    ): array {
        $positions = [];
        foreach ($selection->getRecords() as $record) {
            $identity = $record['evidence']->getQuote()->getPackageIdentity();
            $runtime->claimSelectionTarget($identity);
            $positions[ $runtime->claimedPackagePosition() ] = $identity->getSelectedRateId();
        }

        return $positions;
    }

    /** @return array<string, int|string|null> */
    private function aggregateView(PreparedGroupSelection $selection): array
    {
        $days = $selection->getEstimatedDeliveryDays();

        return array_merge(
            $this->aggregateResponse($selection),
            [
                'price_label' => self::priceLabel($selection->getTotalPrice()->getMinorUnits()),
                'eta_label'   => is_int($days)
                    ? sprintf(
                        /* translators: %d: estimated number of delivery days. */
                        _n('%d day', '%d days', $days, 'yandex-delivery-for-woocommerce'),
                        $days,
                    )
                    : __('Delivery time to be confirmed', 'yandex-delivery-for-woocommerce'),
            ],
        );
    }

    private static function priceLabel(int $minorUnits): string
    {
        $major = intdiv($minorUnits, 100);
        $minor = $minorUnits % 100;

        return sprintf('%d.%02d ₽', $major, $minor);
    }

    private static function preparedEvidence(
        WordPressCheckoutRuntime $runtime,
        PackageIdentity $identity,
        SelectionSnapshot $selection
    ): PreparedEvidence {
        $parts = $runtime->packageEvidence($identity, $selection);

        return PreparedEvidence::fromParts(
            $parts['quote'],
            $parts['resolved'],
            $parts['source_platform_station_id'],
            $parts['payment_decision'],
            $parts['instance_settings_revision'],
            PreparedDestination::pickup(
                $selection,
                $parts['request']->getDestinationFingerprint(),
                $parts['package_input']->getDestination(),
            ),
            null,
            $parts['payment_gateway_id'],
            $parts['standalone_dropoff'],
        );
    }

    /** @param int|string $position */
    private function invalidateClaimedShippingCache(\WC_Session $session, $position): void
    {
        $key = 'shipping_for_package_' . $position;
        unset($session->{$key});
    }

    private function runtime(): WordPressCheckoutRuntime
    {
        $runtime = null === $this->runtimeFactory
            ? new WordPressCheckoutRuntime()
            : call_user_func($this->runtimeFactory);
        if (! $runtime instanceof WordPressCheckoutRuntime) {
            throw new InvalidArgumentException('Checkout runtime composition is invalid.');
        }

        return $runtime;
    }

    private function groupSelectionStore(
        ?\WC_Session $session = null,
        ?SystemClock $clock = null
    ): WooSessionGroupSelectionStore {
        return new WooSessionGroupSelectionStore(
            $session ?? $this->session(),
            $clock ?? new SystemClock(),
            new PreparedGroupSelectionCodec(),
        );
    }

    private function groupPreviewStore(
        ?\WC_Session $session = null,
        ?SystemClock $clock = null
    ): WooSessionGroupPreviewStore {
        return new WooSessionGroupPreviewStore(
            $session ?? $this->session(),
            $clock ?? new SystemClock(),
            new PreparedGroupSelectionCodec(),
        );
    }

    private function session(): \WC_Session
    {
        if (! function_exists('WC')) {
            throw new InvalidArgumentException('WooCommerce session is unavailable.');
        }
        $wc = WC();
        if (! is_object($wc) || ! isset($wc->session) || ! $wc->session instanceof \WC_Session) {
            throw new InvalidArgumentException('WooCommerce session is unavailable.');
        }

        return $wc->session;
    }

    /** @param array<string, bool|int|string> $context */
    private function report(string $code, string $operation, \Throwable $failure, array $context = []): void
    {
        if (null === $this->logger || $failure instanceof IncompleteCheckoutAddress) {
            return;
        }
        try {
            $this->logger->error(
                $code,
                array_merge(
                    [
                        'component'    => 'checkout',
                        'operation'    => $operation,
                        'failure_type' => get_class($failure),
                    ],
                    $context,
                ),
            );
        } catch (\Throwable $loggingFailure) {
        }
    }
}
