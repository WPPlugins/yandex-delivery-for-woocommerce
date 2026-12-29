<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Composition\Checkout;

use DateTimeImmutable;
use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Checkout\Policy\PaymentMethodMapping;
use Yandex\Delivery\WooCommerce\Application\Selection\PickupGroupPaymentPolicy;
use Yandex\Delivery\WooCommerce\Application\Selection\PickupGroupSelectionUseCase;
use Yandex\Delivery\WooCommerce\Application\Selection\SelectionException;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\PickupPoint\WpLocationApi;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\WpHttpTransport;
use Yandex\Delivery\WooCommerce\Admin\Onboarding\WordPressOptionOnboardingSettingsStore;
use Yandex\Delivery\WooCommerce\Admin\Secrets\SecretCipher;
use Yandex\Delivery\WooCommerce\Admin\Secrets\SecretStore;
use Yandex\Delivery\WooCommerce\Admin\Secrets\WordPressOptionSecretStorage;
use Yandex\Delivery\WooCommerce\Admin\Settings\SettingsSchema;
use Yandex\Delivery\WooCommerce\Security\Contour\MerchantIdRequirement;
use Yandex\Delivery\WooCommerce\Application\Quote\Cache\RawQuoteCache;
use Yandex\Delivery\WooCommerce\Application\Quote\Fetch\FetchDeliveryQuote;
use Yandex\Delivery\WooCommerce\Application\Quote\Request\QuoteRequestFactory;
use Yandex\Delivery\WooCommerce\Application\Selection\ExactPickupLegQuoteProvider;
use Yandex\Delivery\WooCommerce\Application\Selection\SelectionContext;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Settings\HandoffSettings;
use Yandex\Delivery\WooCommerce\Checkout\DeliveryGroup\CustomerDeliveryGroup;
use Yandex\Delivery\WooCommerce\Checkout\DeliveryGroup\AggregateQuotePolicy;
use Yandex\Delivery\WooCommerce\Checkout\DeliveryGroup\DeliveryLeg;
use Yandex\Delivery\WooCommerce\Checkout\DeliveryGroup\DeliveryLegAvailability;
use Yandex\Delivery\WooCommerce\Checkout\DeliveryGroup\DeliveryMode;
use Yandex\Delivery\WooCommerce\Checkout\DeliveryGroup\ExactDeliveryLegOffer;
use Yandex\Delivery\WooCommerce\Checkout\Package\Identity\PackageIdentityFactory;
use Yandex\Delivery\WooCommerce\Checkout\Package\Input\CheckoutPackageInput;
use Yandex\Delivery\WooCommerce\Checkout\Package\Input\WooPackageInputFactory;
use Yandex\Delivery\WooCommerce\Checkout\Package\Mapping\MappedPackage;
use Yandex\Delivery\WooCommerce\Domain\Model\PlacePlan;
use Yandex\Delivery\WooCommerce\Checkout\Package\Place\AutomaticPlacePlanFactory;
use Yandex\Delivery\WooCommerce\Checkout\Package\Snapshot\ResolvedPackageSnapshotCodec;
use Yandex\Delivery\WooCommerce\Checkout\Package\Snapshot\ResolvedPackageSnapshotFactory;
use Yandex\Delivery\WooCommerce\Checkout\Security\GuardedCheckoutContext;
use Yandex\Delivery\WooCommerce\Checkout\Policy\CheckoutInstanceSettings;
use Yandex\Delivery\WooCommerce\Admin\Settings\DeliveryProfileCodec;
use Yandex\Delivery\WooCommerce\Checkout\Policy\CheckoutOfferPolicy;
use Yandex\Delivery\WooCommerce\Domain\Dto\DeliveryDestination;
use Yandex\Delivery\WooCommerce\Domain\Dto\DeliveryQuote;
use Yandex\Delivery\WooCommerce\Domain\Dto\PickupPoint\PickupPointPage;
use Yandex\Delivery\WooCommerce\Domain\Dto\PickupPoint\PickupPointSearchQuery;
use Yandex\Delivery\WooCommerce\Domain\Dto\QuoteRequest;
use Yandex\Delivery\WooCommerce\Domain\Dto\QuoteSnapshot;
use Yandex\Delivery\WooCommerce\Domain\Dto\ResolvedPackageSnapshot;
use Yandex\Delivery\WooCommerce\Domain\Dto\SelectionSnapshot;
use Yandex\Delivery\WooCommerce\Domain\Dto\WarehouseContext;
use Yandex\Delivery\WooCommerce\Domain\Model\PickupPoint;
use Yandex\Delivery\WooCommerce\Domain\Policy\PaymentDecision;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\PackageIdentity;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\PackageScope;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\Parcel;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\MoneyRUB;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\CanonicalKey;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\QuoteCacheKey;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Session\PreparedGroupSelectionCodec;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Session\WooSessionGroupSelectionStore;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Shipping\CheckoutInstanceSettingsReader;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Shipping\GroupPickupBootstrap;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Shipping\GroupCourierBootstrap;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Shipping\GroupRatePresentation;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Shipping\RateIds;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Shipping\YandexShippingMethod;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Concurrency\WpLock;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Cache\WordPressQuoteCache;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Concurrency\QuoteConcurrencyGuard;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Concurrency\QuoteConcurrencyLimitExceeded;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Concurrency\WpAdvisoryLock;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\Warehouse\DatabaseWarehouseRepository;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\PickupPoint\WpPickupPointApi;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\DeliveryApiConfiguration;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\SystemClock;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\WpHttpYandexClient;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Logging\WooCommerceErrorLogger;
use Yandex\Delivery\WooCommerce\Module\Checkout\CanonicalJson;
use Yandex\Delivery\WooCommerce\Module\Checkout\PreparedEvidence;
use Yandex\Delivery\WooCommerce\Module\Checkout\PreparedDestination;
use Yandex\Delivery\WooCommerce\Module\Checkout\PreparedGroupSelection;
use Yandex\Delivery\WooCommerce\Ports\Clock;
use Yandex\Delivery\WooCommerce\Ports\DeliveryApiErrorException;
use Yandex\Delivery\WooCommerce\Ports\DeliveryApiHttpException;
use Yandex\Delivery\WooCommerce\Ports\DeliveryApiTransportException;
use Yandex\Delivery\WooCommerce\Ports\DeliveryLegPostpayResolver;
use Yandex\Delivery\WooCommerce\Ports\ErrorLogger;
use Yandex\Delivery\WooCommerce\Ports\PickupPointApi;
use Yandex\Delivery\WooCommerce\Security\Contour\ContourRegistry;

/**
 * Server-owned live package, quote, selection, and prepared-evidence adapter.
 *
 * @phpstan-type EvidenceParts array{
 *     resolved: ResolvedPackageSnapshot,
 *     quote: QuoteSnapshot,
 *     request: QuoteRequest,
 *     address_location: string,
 *     source_platform_station_id: string,
 *     standalone_dropoff: bool,
 *     payment_decision: PaymentDecision,
 *     payment_gateway_id: ?string,
 *     instance_settings_revision: string,
 *     package_input: CheckoutPackageInput
 * }
 */
final class WordPressCheckoutRuntime implements
    ExactPickupLegQuoteProvider,
    DeliveryLegPostpayResolver,
    PickupPointApi
{
    private const MARKET_PICKUP_OPERATOR = 'market_l4g';
    private const CITY_PICKUP_MARKET_PRIORITY = 0;
    private const CITY_PICKUP_TERMINAL_PRIORITY = 1;
    private const CITY_PICKUP_PARTNER_PRIORITY = 2;

    /** @var PackageIdentityFactory */ private $identities;
    /** @var PackageIdentity|null */ private $claimed;
    /** @var int|string|null */ private $claimedPackagePosition;
    /** @var bool */ private $selectionTarget = false;
    /** @var callable */ private $pickupPoints;
    /** @var callable */ private $quoteProducer;
    /** @var callable */ private $packageSource;
    /** @var callable */ private $calculatedPackageSource;
    /** @var callable */ private $sessionSource;
    /** @var callable */ private $shippingStateSource;
    /** @var callable */ private $instanceSettingsSource;
    /** @var callable */ private $gatewayStateSource;
    /** @var callable */ private $deliverySourceResolver;
    /** @var callable */ private $productFallbackSource;
    /** @var callable */ private $itemServicesSource;
    /** @var Clock */ private $clock;
    /** @var string|null */ private $verifiedPickupPointId;
    /** @var array<string, array<string, mixed>> */ private $requestEvidence = [];
    /** @var CustomerDeliveryGroup|null */ private $deliveryGroup;
    /** @var CustomerDeliveryGroup|null */ private $preparationGroup;
    /** @var ErrorLogger */ private $logger;
    /** @var PaymentMethodMapping */ private $paymentMethods;

    /**
     * @param callable|null $pickupPoints Receives operation and typed argument.
     * @param callable|null $quoteProducer Receives identity, snapshot, type, address, point, and payment.
     * @param callable|null $packageSource Returns the active raw Woo shipping packages with original keys.
     * @param callable|null $sessionSource Returns the active WC_Session.
     * @param callable|null $shippingStateSource Returns the current cart's selected rates, keyed by package position.
     * @param callable|null $instanceSettingsSource Receives an instance ID and returns its canonical checkout settings.
     * @param callable|null $gatewayStateSource Returns selected and known-online Woo gateway IDs.
     * @param callable|null $deliverySourceResolver Receives the server package and scope.
     * @param callable|null $calculatedPackageSource Returns Woo packages after rates were materialized.
     */
    public function __construct(
        ?callable $pickupPoints = null,
        ?PackageIdentityFactory $identities = null,
        ?callable $quoteProducer = null,
        ?callable $packageSource = null,
        ?callable $sessionSource = null,
        ?Clock $clock = null,
        ?callable $shippingStateSource = null,
        ?callable $instanceSettingsSource = null,
        ?callable $gatewayStateSource = null,
        ?callable $deliverySourceResolver = null,
        ?callable $productFallbackSource = null,
        ?callable $itemServicesSource = null,
        ?callable $calculatedPackageSource = null,
        ?ErrorLogger $logger = null,
        ?PaymentMethodMapping $paymentMethods = null
    ) {
        $stored = function_exists('get_option') ? get_option(SettingsSchema::OPTION_NAME, []) : [];
        $this->paymentMethods = $paymentMethods ?? new PaymentMethodMapping($stored['payment_methods'] ?? []);
        $settingsReader = new CheckoutInstanceSettingsReader();
        $usesCanonicalSettingsReader = null === $instanceSettingsSource;
        $this->identities    = $identities ?? new PackageIdentityFactory();
        $this->pickupPoints  = $pickupPoints ?? [ $this, 'configuredPickupPoints' ];
        $this->quoteProducer = $quoteProducer ?? [ $this, 'providerQuote' ];
        $this->packageSource = $packageSource ?? [ $this, 'wooPackages' ];
        $this->calculatedPackageSource = $calculatedPackageSource
            ?? (null === $packageSource ? [ $this, 'wooCalculatedPackages' ] : $this->packageSource);
        $this->sessionSource = $sessionSource ?? [ $this, 'wooSession' ];
        $this->shippingStateSource = $shippingStateSource ?? [ $this, 'wooSelectedShippingRates' ];
        $this->instanceSettingsSource = $instanceSettingsSource
            ?? static function (string $instanceId) use ($settingsReader): CheckoutInstanceSettings {
                return $settingsReader->read($instanceId);
            };
        $this->gatewayStateSource = $gatewayStateSource ?? [ $this, 'wooGatewayState' ];
        $this->deliverySourceResolver = $deliverySourceResolver ?? [ $this, 'wordPressDeliverySource' ];
        $this->productFallbackSource = $productFallbackSource ?? (
            $usesCanonicalSettingsReader
                ? static function (string $instanceId) use ($settingsReader): array {
                    return $settingsReader->readEffective($instanceId)->getProductPhysicalFallback();
                }
            : static function (): array {
                return DeliveryProfileCodec::defaults()['product_physical_fallback'];
            }
        );
        $this->itemServicesSource = $itemServicesSource ?? (
            $usesCanonicalSettingsReader
                ? static function (string $instanceId) use ($settingsReader): array {
                    return $settingsReader->readEffective($instanceId)->getItemServices();
                }
            : static function (): array {
                return DeliveryProfileCodec::defaults()['item_services'];
            }
        );
        $this->clock         = $clock ?? new SystemClock();
        $this->logger        = $logger ?? new WooCommerceErrorLogger();
    }

    /**
     * @param array<int,array<string,mixed>> $packages
     * @param callable(PackageScope,MappedPackage):?PlacePlan $orderPlan
     */
    public static function forOrder(int $orderId, array $packages, string $gateway, callable $orderPlan): self
    {
        $rates = [];
        foreach ($packages as $index => $package) {
            $rates[$index] = array_key_first($package['rates']);
        }
        $runtime = new self(
            null,
            null,
            null,
            static function () use ($packages): array {
                return $packages;
            },
            null,
            null,
            static function () use ($rates): array {
                return $rates;
            },
            null,
            static function () use ($gateway): array {
                $online = in_array($gateway, ['cod', 'bacs', 'cheque'], true) ? [] : [$gateway];
                return [
                    'selected' => $gateway,
                    'online' => apply_filters('yandex_delivery_checkout_online_gateway_ids', $online),
                ];
            },
        );
        $runtime->orderPlan = $orderPlan;
        $runtime->orderCacheIdentity = 'merchant-order:' . $orderId;

        return $runtime;
    }

    /** @var string|null */
    private $orderCacheIdentity;

    /** @var (callable(PackageScope,MappedPackage):?PlacePlan)|null */
    private $orderPlan;

    public function claim(PackageIdentity $identity): void
    {
        $this->selectionTarget = false;
        $this->claimedPackagePosition = null;
        $this->assertIdentityEnabled($identity);
        $this->package($identity);
        $this->claimed = $identity;
    }

    /**
     * Selection may quote the pickup counterpart before that server-priced rate
     * exists in Woo's package. The active package key and Yandex instance remain
     * exact; only persistence requires the chosen rate itself to match.
     */
    public function claimSelectionTarget(PackageIdentity $identity): void
    {
        $this->claimed                = null;
        $this->claimedPackagePosition = null;
        $this->selectionTarget        = false;
        if (! $this->isPickupIdentity($identity)) {
            throw new InvalidArgumentException('Checkout selection requires the pickup rate target.');
        }
        if (! $this->instanceSettings($identity->getScope())->isPickupEnabled()) {
            throw new InvalidArgumentException('Pickup is disabled for this shipping-method instance.');
        }
        // Store API extension requests rebuild raw Woo packages without the
        // calculated `rates` member. Establish the exact chosen Yandex group
        // first so selectionPackage() can trust that scoped membership while
        // final checkout still requires the materialized rate separately.
        if (null === $this->preparationGroup) {
            $this->deliveryGroup();
        }
        $match                        = $this->selectionPackage($identity);
        $this->selectionTarget        = true;
        $this->claimed                = $identity;
        $this->claimedPackagePosition = $match['position'];
    }

    /** @return int|string */
    public function claimedPackagePosition()
    {
        if (! $this->selectionTarget || null === $this->claimedPackagePosition) {
            throw new InvalidArgumentException('No checkout selection package position was claimed.');
        }

        return $this->claimedPackagePosition;
    }

    public function resolve(GuardedCheckoutContext $checkout): SelectionContext
    {
        $identity = $this->requiredClaim();
        $resolved = $this->resolvedPackage($this->package($identity), $identity->getScope());

        return new SelectionContext($checkout->getBindingHash(), $identity, $resolved->getFingerprint());
    }

    public function search(PickupPointSearchQuery $query): PickupPointPage
    {
        $result = call_user_func($this->pickupPoints, 'search', $query);
        if (! $result instanceof PickupPointPage) {
            throw new InvalidArgumentException('Pickup point provider returned an unsafe page.');
        }

        [ $fittingRequired, $partialRefusalRequired ] = $this->requiredItemServices();

        return new PickupPointPage(array_values(array_filter(
            $result->customerSelectablePoints(),
            static function (PickupPoint $point) use ($fittingRequired, $partialRefusalRequired): bool {
                return $point->supportsItemServices($fittingRequired, $partialRefusalRequired);
            },
        )));
    }

    /**
     * Re-resolve the active server package before applying the only customer
     * payment filter accepted by the provider search contract.
     */
    public function authorizePickupSearch(
        PackageIdentity $identity,
        PickupPointSearchQuery $query
    ): PickupPointSearchQuery {
        $this->claimSelectionTarget($identity);
        $policy = new PickupGroupPaymentPolicy();
        $paymentMethod = $policy->searchMethod($policy->decide($this->deliveryGroup(), $this));

        return $query->withPaymentMethod($paymentMethod);
    }

    /** Returns the one current server-owned group without trusting browser leg data. */
    public function deliveryGroup(): CustomerDeliveryGroup
    {
        if (null !== $this->deliveryGroup) {
            return $this->deliveryGroup;
        }

        $members = [];
        foreach ($this->groupIdentities() as $identity) {
            $members[] = [
                'scope'   => $identity->getScope(),
                'package' => $this->groupPackage($identity),
            ];
        }

        $this->deliveryGroup = $this->buildDeliveryGroup($members);

        return $this->deliveryGroup;
    }

    /**
     * @param array<int, array{scope: PackageScope, package: array<string, mixed>}> $members
     */
    private function buildDeliveryGroup(array $members): CustomerDeliveryGroup
    {
        $legs                   = [];
        $destinationFingerprint = null;
        foreach ($members as $member) {
            $scope      = $member['scope'];
            $package    = $member['package'];
            $input      = $this->packageInput($package, $scope);
            $resolved   = $this->resolvedPackageInput($input);
            $settings   = $this->instanceSettings($scope);
            $source     = $this->deliverySource($package, $scope);
            $destination = QuoteRequestFactory::destinationAddressFingerprint(
                $input->getDestination()->toArray(),
            );
            if (null !== $destinationFingerprint && ! hash_equals($destinationFingerprint, $destination)) {
                throw new InvalidArgumentException('Multi-address Yandex Delivery groups are unsupported.');
            }
            $destinationFingerprint = $destination;
            $legs[] = new DeliveryLeg(
                $resolved,
                $source->getPlatformStationId(),
                $settings->getRevision(),
                new DeliveryLegAvailability(
                    $settings->isCourierEnabled(),
                    $settings->isPickupEnabled(),
                ),
                $source->isStandaloneDropoff(),
            );
        }
        if ([] === $legs || null === $destinationFingerprint) {
            throw new InvalidArgumentException('An active Yandex Delivery group is required.');
        }

        return new CustomerDeliveryGroup($legs, $destinationFingerprint);
    }

    public function currentDeliveryMode(): string
    {
        $group = $this->deliveryGroup();

        return $this->selectedGroupMode($group);
    }

    public function hasYandexDeliveryGroup(): bool
    {
        return [] !== $this->groupIdentities();
    }

    /** Compatibility name for pickup controllers; membership itself is mode-agnostic. */
    public function pickupDeliveryGroup(): CustomerDeliveryGroup
    {
        return $this->deliveryGroup();
    }

    public function isPostpayEnabled(DeliveryLeg $leg): bool
    {
        $current  = $this->currentGroupLeg($leg);
        $settings = $this->instanceSettings($current->getScope());
        if (! hash_equals($current->getInstanceSettingsRevision(), $settings->getRevision())) {
            throw new InvalidArgumentException('Delivery leg instance settings are stale.');
        }

        return PaymentDecision::CARD_ON_RECEIPT === $this->paymentMethods->decide(
            $this->gatewayState()['selected'],
            $settings,
        )->getValue();
    }

    public function quotePickupLeg(
        DeliveryLeg $leg,
        PickupPoint $point,
        PaymentDecision $paymentDecision
    ): ExactDeliveryLegOffer {
        $current = $this->currentGroupLeg($leg);
        if (
            null === $this->verifiedPickupPointId
            || ! hash_equals($this->verifiedPickupPointId, $point->getId())
        ) {
            throw new InvalidArgumentException('The group pickup point was not verified by the server.');
        }
        if (
            PaymentDecision::CARD_ON_RECEIPT === $paymentDecision->getValue()
            && ! $this->isPostpayEnabled($current)
        ) {
            throw new InvalidArgumentException('Postpay is unavailable for one delivery leg.');
        }

        $identity = new PackageIdentity(
            $current->getScope(),
            RateIds::pickupRateId((int) $current->getScope()->getShippingMethodInstanceId()),
        );
        $this->claimSelectionTarget($identity);
        $parts = $this->produce(
            $identity,
            DeliveryDestination::PICKUP,
            $point->getId(),
            null,
            $paymentDecision,
        );
        $this->requestEvidence[ $identity->toKey() ] = $parts;

        return new ExactDeliveryLegOffer(
            $current,
            DeliveryMode::PICKUP,
            $parts['quote'],
            $parts['source_platform_station_id'],
        );
    }

    public function findById(string $pickupPointId): PickupPoint
    {
        try {
            $result = call_user_func($this->pickupPoints, 'find', $pickupPointId);
        } catch (DeliveryApiErrorException $exception) {
            if ('pickup_point_id_mismatch' === $exception->getApiCode()) {
                throw new InvalidArgumentException('The requested point is unavailable for customer selection.');
            }

            throw $exception;
        }
        [ $fittingRequired, $partialRefusalRequired ] = $this->requiredItemServices();
        if (
            ! $result instanceof PickupPoint
            || ! hash_equals($pickupPointId, $result->getId())
            || ! $result->isCustomerSelectable()
            || ! $result->supportsItemServices($fittingRequired, $partialRefusalRequired)
        ) {
            throw new InvalidArgumentException('The requested point is unavailable for customer selection.');
        }
        $this->verifiedPickupPointId = $result->getId();

        return $result;
    }

    /**
     * Called only by the shipping method composition filter. Quote failures are
     * handled by CheckoutModule by returning an unprepared package (no rate).
     *
     * @param array<string, mixed> $package
     * @return array<string, mixed>
     */
    public function prepareShippingPackage(array $package, int $instanceId): array
    {
        $original = $package;
        unset(
            $original[ YandexShippingMethod::PACKAGE_QUOTE_SNAPSHOT ],
            $original[ YandexShippingMethod::PACKAGE_PICKUP_QUOTE_SNAPSHOT ],
            $original[ YandexShippingMethod::PACKAGE_PICKUP_BOOTSTRAP ],
            $original[ YandexShippingMethod::PACKAGE_COURIER_GROUP_RATE ],
            $original[ YandexShippingMethod::PACKAGE_COURIER_GROUP_BOOTSTRAP ],
            $original[ YandexShippingMethod::PACKAGE_PICKUP_GROUP_RATE ],
            $original[ YandexShippingMethod::PACKAGE_PICKUP_GROUP_BOOTSTRAP ],
        );
        $this->initializeNativeDefault($original, $instanceId);
        $courier = $this->identityFor($original, RateIds::courierRateId($instanceId));
        $pickup  = $this->identityFor($original, RateIds::pickupRateId($instanceId));
        $selectedIdentities = $this->groupIdentities();
        $group = $this->preparationDeliveryGroup($original, $instanceId);
        $this->assertGroupContainsScope($group, $courier->getScope());
        $mode = count($selectedIdentities) === $group->getLegCount()
            ? $this->selectedGroupMode($group)
            : null;
        $this->preparationGroup = $group;

        try {
            $courierAddressReady = $this->isCourierGroupAddressReady($group);
            $courierSelection = null;
            if (
                $group->getAvailability()->isAvailable(DeliveryMode::COURIER)
                && $courierAddressReady
            ) {
                $courierSelection = $this->prepareCourierShippingSelection($group, $mode);
            }

            $pickupSelection = null;
            if ($group->getAvailability()->isAvailable(DeliveryMode::PICKUP)) {
                try {
                    $pickupSelection = $this->preparedGroupSelection(DeliveryMode::PICKUP);
                } catch (\Throwable $exception) {
                }
            }

            if (null !== $courierSelection) {
                $original[ YandexShippingMethod::PACKAGE_COURIER_GROUP_RATE ] = new GroupRatePresentation(
                    $group,
                    $courierSelection,
                    $courier,
                );
            } elseif (
                $group->getAvailability()->isAvailable(DeliveryMode::COURIER)
                && ! $courierAddressReady
            ) {
                $leg = $this->groupLeg($group, $courier->getScope());
                $original[ YandexShippingMethod::PACKAGE_COURIER_GROUP_BOOTSTRAP ] = new GroupCourierBootstrap(
                    $group,
                    $courier,
                    $leg->getPackage()->getFingerprint(),
                );
            }
            if (null !== $pickupSelection) {
                $original[ YandexShippingMethod::PACKAGE_PICKUP_GROUP_RATE ] = new GroupRatePresentation(
                    $group,
                    $pickupSelection,
                    $pickup,
                );
            } elseif (
                $group->getAvailability()->isAvailable(DeliveryMode::PICKUP)
            ) {
                $leg = $this->groupLeg($group, $pickup->getScope());
                $original[ YandexShippingMethod::PACKAGE_PICKUP_GROUP_BOOTSTRAP ] = new GroupPickupBootstrap(
                    $group,
                    $pickup,
                    $leg->getPackage()->getFingerprint(),
                    ! empty($original['_ydwc_checkout_city_price'])
                        ? $this->cityPickupPrice($group, $pickup, $original)
                        : $this->storedPickupPrice($group),
                );
            }

            return $original;
        } finally {
            $this->preparationGroup = null;
        }
    }

    public function isCourierGroupAddressReady(CustomerDeliveryGroup $group): bool
    {
        foreach ($group->getLegs() as $leg) {
            $identity = $this->modeIdentity($leg, DeliveryMode::COURIER);
            $package  = $this->selectionPackage($identity)['package'];
            if (! $this->packageInput($package, $identity->getScope())->getDestination()->hasStreetAddress()) {
                return false;
            }
        }

        return true;
    }

    private function storedPickupPrice(CustomerDeliveryGroup $group): ?MoneyRUB
    {
        $estimate = $this->pickupEstimate($group);
        return null === $estimate ? null : $estimate->getTotalPrice();
    }

    /** @param array<string, mixed> $package */
    private function cityPickupPrice(CustomerDeliveryGroup $group, PackageIdentity $identity, array $package): ?MoneyRUB
    {
        if ($identity->getScope()->toKey() !== $group->getCanonicalOwner()->getScope()->toKey()) {
            return null;
        }
        $address = $this->packageInput($package, $identity->getScope())->getDestination()->toArray();
        $payments = new PickupGroupPaymentPolicy();
        try {
            $variants = call_user_func($this->pickupPoints, 'detect', $address['city']);
            $city = preg_quote($address['city'], '/');
            $matches = [];
            foreach ($variants as $variant) {
                if (preg_match('/(?:^|,)\s*(?:г(?:ород)?[. ]+)?' . $city . '\s*(?:,|$)/iu', $variant->getAddress())) {
                    $matches[$variant->getGeoId()] = true;
                }
            }
            if (1 !== count($matches)) {
                return null;
            }
            $query = PickupPointSearchQuery::inCityForPickup(
                (int) array_key_first($matches),
                $payments->searchMethod($payments->decide($group, $this)),
            );
            $candidates = call_user_func($this->pickupPoints, 'city_candidates', $query);
            $quotes = new PickupGroupSelectionUseCase(
                $this,
                $this,
                $this,
                $payments,
                new AggregateQuotePolicy(),
                $this->clock,
            );
            $prices = [];
            foreach ($candidates->getPoints() as $point) {
                $priority = self::cityPickupPriority($point);
                if (null === $priority || isset($prices[$priority])) {
                    continue;
                }
                $prices[$priority] = null;
                try {
                    $selection = $quotes->select($group, $point->getId());
                    if ($priority === self::cityPickupPriority($selection->getPickupPoint())) {
                        $prices[$priority] = $selection->getAggregateQuote()->getTotalPrice()->getMinorUnits();
                    }
                } catch (InvalidArgumentException | DeliveryApiErrorException | SelectionException $unavailable) {
                    // A point may have stopped accepting this delivery since the city search.
                }
            }
            // An unresolved group could be cheaper than the priced groups.
            if ([] !== $prices && ! in_array(null, $prices, true)) {
                return MoneyRUB::fromMinorUnits(min($prices));
            }
        } catch (\Throwable $unavailable) {
            // The unpriced native rate still lets the customer request an exact point quote.
        }

        return null;
    }

    private static function cityPickupPriority(PickupPoint $point): ?int
    {
        if ($point->isPostamat()) {
            return self::CITY_PICKUP_TERMINAL_PRIORITY;
        }
        if (PickupPoint::TYPE_PICKUP_POINT !== $point->getType()) {
            return null;
        }
        if ($point->isMarketPartner()) {
            return self::CITY_PICKUP_PARTNER_PRIORITY;
        }

        // Older list responses can omit the operator on staffed pickup points.
        return self::MARKET_PICKUP_OPERATOR === $point->getOperatorId()
            ? self::CITY_PICKUP_MARKET_PRIORITY
            : self::CITY_PICKUP_PARTNER_PRIORITY;
    }

    public function pickupEstimate(CustomerDeliveryGroup $group): ?PreparedGroupSelection
    {
        $store = new \Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Session\WooSessionGroupPreviewStore(
            $this->session(),
            $this->clock,
            new \Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Session\PreparedGroupSelectionCodec(),
            true,
        );
        $estimate = $store->get($group);
        if (null !== $estimate) {
            try {
                $estimate->assertPaymentContext($this->pickupPaymentContextFingerprint());
            } catch (\Throwable $stale) {
                $store->remove();
                return null;
            }
        }

        return $estimate;
    }

    private function prepareCourierShippingSelection(
        CustomerDeliveryGroup $group,
        ?string $mode
    ): ?PreparedGroupSelection {
        $quote = function () use ($group, $mode): PreparedGroupSelection {
            return DeliveryMode::COURIER === $mode
                ? $this->courierGroupSelection($group, true)
                : $this->quoteCourierGroup($group);
        };

        try {
            return $quote();
        } catch (\Throwable $failure) {
            $retriable = $this->isRetriableCourierQuoteFailure($failure);
            $this->reportCourierQuoteFailure($failure, 1, $retriable, $group);
            if (! $retriable) {
                return null;
            }
        }

        try {
            return $quote();
        } catch (\Throwable $failure) {
            $this->reportCourierQuoteFailure($failure, 2, false, $group);

            return null;
        }
    }

    private function isRetriableCourierQuoteFailure(\Throwable $failure): bool
    {
        if ($failure instanceof InvalidArgumentException || $failure instanceof DeliveryApiErrorException) {
            return false;
        }
        if ($failure instanceof DeliveryApiHttpException) {
            $status = $failure->getStatusCode();

            return in_array($status, [ 408, 425, 429 ], true) || 500 <= $status;
        }

        return $failure instanceof DeliveryApiTransportException
            || $failure instanceof QuoteConcurrencyLimitExceeded;
    }

    private function reportCourierQuoteFailure(
        \Throwable $failure,
        int $attempt,
        bool $retriable,
        CustomerDeliveryGroup $group
    ): void {
        $context = [
            'component'    => 'checkout',
            'operation'    => 'courier_quote',
            'failure_type' => get_class($failure),
            'attempt'      => $attempt,
            'retriable'    => $retriable,
            'leg_count'    => $group->getLegCount(),
            'correlation'  => substr(hash('sha256', $group->getFingerprint()), 0, 32),
        ];
        if ($failure instanceof DeliveryApiHttpException) {
            $context['http_status'] = $failure->getStatusCode();
        }
        try {
            $this->logger->error(
                $retriable ? 'checkout.courier_quote_retry' : 'checkout.courier_quote_failed',
                $context,
            );
        } catch (\Throwable $loggingFailure) {
        }
    }

    /** @param array<string, mixed> $currentPackage */
    private function preparationDeliveryGroup(array $currentPackage, int $instanceId): CustomerDeliveryGroup
    {
        $packages          = $this->packages();
        $selected          = $this->selectedShippingRates();
        $stored            = $this->session()->get('chosen_shipping_methods', []);
        $currentPackageKey = $this->identities->getPackageKey($currentPackage);
        $members           = [];
        foreach ($packages as $position => $package) {
            if (! is_array($package)) {
                continue;
            }
            $packageKey = $this->identities->getPackageKey($package);
            $resolvedInstance = hash_equals($currentPackageKey, $packageKey)
                ? $instanceId
                : $this->initialPackageInstanceId(
                    $package,
                    $selected[ $position ] ?? false,
                    is_array($stored) ? ($stored[ $position ] ?? false) : false,
                );
            if (null === $resolvedInstance) {
                continue;
            }
            $members[] = [
                'scope'   => new PackageScope($packageKey, (string) $resolvedInstance),
                'package' => $package,
            ];
        }

        return $this->buildDeliveryGroup($members);
    }

    /**
     * Woo 7.3 starts a fresh shipping calculation with one literal false per
     * package. Seed the product-defined native default atomically so the
     * first Yandex calculation can quote the complete group without waiting
     * for a rate that cannot exist until this method returns.
     */
    /** @param array<string, mixed> $currentPackage */
    private function initializeNativeDefault(array $currentPackage, int $instanceId): void
    {
        $packages = $this->packages();
        $reported = call_user_func($this->shippingStateSource);
        $session  = $this->session();
        $stored   = $session->get('chosen_shipping_methods', []);
        if (
            [] === $packages
            || ! is_array($reported)
            || ! is_array($stored)
            || array_diff_key($reported, $packages)
            || array_diff_key($stored, $packages)
        ) {
            return;
        }

        $empty = array_fill_keys(array_keys($packages), false);
        $reported += $empty;
        $stored += $empty;
        $instances         = [];
        $courierCommon     = true;
        $pickupCommon      = true;
        $currentPackageKey = $this->identities->getPackageKey($currentPackage);
        foreach ($packages as $position => $package) {
            if (! is_array($package)) {
                return;
            }
            $packageKey = $this->identities->getPackageKey($package);
            $resolvedInstance = hash_equals($currentPackageKey, $packageKey)
                ? $instanceId
                : $this->initialPackageInstanceId($package, $reported[ $position ], $stored[ $position ]);
            if (null === $resolvedInstance) {
                $resolvedInstance = $instanceId;
            }
            $scope         = new PackageScope($packageKey, (string) $resolvedInstance);
            $settings      = $this->instanceSettings($scope);
            $courierCommon = $courierCommon && $settings->isCourierEnabled();
            $pickupCommon  = $pickupCommon && $settings->isPickupEnabled();
            $instances[ $position ] = $resolvedInstance;
        }
        $mode = $courierCommon
            ? DeliveryMode::COURIER
            : ($pickupCommon ? DeliveryMode::PICKUP : null);
        if (null === $mode) {
            return;
        }

        $selected       = [];
        $hasPlaceholder = false;
        foreach ($packages as $position => $package) {
            $expected = DeliveryMode::COURIER === $mode
                ? RateIds::courierRateId($instances[ $position ])
                : RateIds::pickupRateId($instances[ $position ]);
            $identity = $this->identityFor($package, $expected);
            $this->assertIdentityEnabled($identity);
            $reportedRate = in_array($reported[ $position ], [false, null, ''], true)
                ? null
                : $this->shippingRateId($reported[ $position ]);
            $storedRate = in_array($stored[ $position ], [false, null, ''], true)
                ? null
                : $this->shippingRateId($stored[ $position ]);
            if (
                (null !== $reportedRate && ! hash_equals($expected, $reportedRate))
                || (null !== $storedRate && ! hash_equals($expected, $storedRate))
            ) {
                return;
            }
            $hasPlaceholder = $hasPlaceholder || null === $reportedRate || null === $storedRate;
            $selected[ $position ] = $expected;
        }
        if (! $hasPlaceholder) {
            return;
        }

        $session->set('chosen_shipping_methods', $selected);
        if ($session->get('chosen_shipping_methods', null) !== $selected) {
            throw new InvalidArgumentException('WooCommerce native delivery default could not be initialized.');
        }
        $this->deliveryGroup = null;
    }

    /**
     * @param array<string, mixed> $package
     * @param mixed $reportedRate
     * @param mixed $storedRate
     */
    private function initialPackageInstanceId(array $package, $reportedRate, $storedRate): ?int
    {
        $instances = [];
        foreach ([ $reportedRate, $storedRate ] as $rate) {
            $rateId = false === $rate ? null : $this->shippingRateId($rate);
            if (
                is_string($rateId)
                && preg_match('/^yandex_delivery_(?:courier|pickup):([1-9][0-9]*)$/', $rateId, $matches)
            ) {
                $instances[ (int) $matches[1] ] = true;
            }
        }
        $rates = $package['rates'] ?? null;
        if (is_array($rates)) {
            foreach ($rates as $key => $rate) {
                $rateId = is_string($key) ? $key : $this->shippingRateId($rate);
                if (
                    is_string($rateId)
                    && preg_match('/^yandex_delivery_(?:courier|pickup):([1-9][0-9]*)$/', $rateId, $matches)
                ) {
                    $instances[ (int) $matches[1] ] = true;
                }
            }
        }

        return 1 === count($instances) ? (int) array_key_first($instances) : null;
    }

    /** @return PackageIdentity[] Exact package-position/chosen-rate pairs, Yandex only. */
    public function activeIdentities(): array
    {
        $identities = $this->groupIdentities();
        $packages   = $this->calculatedPackages();
        $selected   = $this->selectedShippingRates();
        foreach ($identities as $identity) {
            $matches = 0;
            foreach ($packages as $position => $package) {
                if (
                    ! is_array($package)
                    || ! isset($selected[ $position ])
                    || ! hash_equals($identity->getSelectedRateId(), $selected[ $position ])
                    || ! hash_equals(
                        $identity->getScope()->getPackageKey(),
                        $this->identities->getPackageKey($package),
                    )
                ) {
                    continue;
                }
                $this->assertRatePresent($package, $selected[ $position ]);
                ++$matches;
            }
            if (1 !== $matches) {
                $this->groupSelectionStore()->remove();
                throw new InvalidArgumentException('The current Yandex shipping rate is missing or ambiguous.');
            }
        }

        return $identities;
    }

    /**
     * Server-owned Yandex group membership from raw Woo packages and chosen
     * method IDs. Unlike activeIdentities(), this is safe during rate calculation.
     *
     * @return PackageIdentity[]
     */
    private function groupIdentities(): array
    {
        $selected   = $this->selectedShippingRates();
        $packages   = $this->packages();
        $identities = [];
        $seen       = [];
        foreach ($selected as $position => $rateId) {
            if (
                $this->isYandexRateId($rateId)
                && (! array_key_exists($position, $packages) || ! is_array($packages[ $position ]))
            ) {
                throw new InvalidArgumentException('The current Yandex shipping package is unavailable.');
            }
        }
        foreach ($packages as $position => $package) {
            if (
                ! is_array($package)
                || ! array_key_exists($position, $selected)
                || ! $this->isYandexRateId($selected[ $position ])
            ) {
                continue;
            }
            $identity = $this->identityFor($package, $selected[ $position ]);
            try {
                $this->assertIdentityEnabled($identity);
            } catch (\Throwable $exception) {
                $this->groupSelectionStore()->remove();
                throw $exception;
            }
            if (isset($seen[ $identity->toKey() ])) {
                $this->groupSelectionStore()->remove();
                throw new InvalidArgumentException('Active shipping package identities are ambiguous.');
            }
            $seen[ $identity->toKey() ] = true;
            $identities[]               = $identity;
        }

        return $identities;
    }

    /**
     * @return EvidenceParts
     */
    public function packageEvidence(PackageIdentity $identity, ?SelectionSnapshot $selection = null): array
    {
        $package = $this->isPickupIdentity($identity)
            ? $this->selectionPackage($identity)['package']
            : $this->package($identity);
        if (isset($this->requestEvidence[ $identity->toKey() ])) {
            /** @var EvidenceParts $parts */
            $parts = $this->requestEvidence[ $identity->toKey() ];

            return $parts;
        }
        if ($this->isPickupIdentity($identity)) {
            $groupSelection = $this->preparedPickupGroupSelection();
            $storedSelection = $groupSelection->getSelection($identity);
            if (
                null === $selection
                || null === $storedSelection
                || ! hash_equals(
                    $selection->getPackageIdentity()->toKey(),
                    $storedSelection->getPackageIdentity()->toKey(),
                )
                || ! hash_equals($selection->getQuoteId(), $storedSelection->getQuoteId())
            ) {
                throw new InvalidArgumentException('Required group pickup selection is missing or stale.');
            }

            return $this->validateEvidence(
                $identity,
                $package,
                $groupSelection->getEvidence($identity),
                $selection,
            );
        }

        $groupSelection = $this->preparedGroupSelection(DeliveryMode::COURIER);

        return $this->validateEvidence(
            $identity,
            $package,
            $groupSelection->getEvidence($identity),
            null,
        );
    }

    /** Final checkout requires Woo to have materialized the selected rate. */
    public function assertSelectedRateMaterialized(PackageIdentity $identity): void
    {
        $matches  = 0;
        $selected = $this->selectedShippingRates();
        foreach ($this->calculatedPackages() as $position => $package) {
            if (
                ! is_array($package)
                || ! hash_equals(
                    $this->identities->getPackageKey($package),
                    $identity->getScope()->getPackageKey(),
                )
                || ! isset($selected[ $position ])
                || ! hash_equals($identity->getSelectedRateId(), $selected[ $position ])
            ) {
                continue;
            }
            $this->assertRatePresent($package, $identity->getSelectedRateId());
            ++$matches;
        }
        if (1 !== $matches) {
            throw new InvalidArgumentException('The selected group rate is not materialized in WooCommerce.');
        }
    }

    /**
     * Returns only a complete, unexpired group whose every leg still matches
     * current cart, address, payment, source and instance settings.
     */
    public function preparedPickupGroupSelection(): PreparedGroupSelection
    {
        return $this->preparedGroupSelection(DeliveryMode::PICKUP);
    }

    /** Produces one complete exact courier alternative without persisting partial state. */
    public function quoteCourierGroup(?CustomerDeliveryGroup $group = null): PreparedGroupSelection
    {
        $preparedGroup = $group;
        $group = $group ?? $this->deliveryGroup();
        if (! $group->getAvailability()->isAvailable(DeliveryMode::COURIER)) {
            throw new InvalidArgumentException('Courier is unavailable for the complete delivery group.');
        }
        if (null !== $preparedGroup) {
            return $this->courierGroupSelection($group, false);
        }
        try {
            return $this->preparedGroupSelection(DeliveryMode::COURIER);
        } catch (\Throwable $missing) {
            return $this->courierGroupSelection($group, false);
        }
    }

    /**
     * Returns the one complete current group selection for the required mode.
     * A different valid mode is not stale and is therefore never deleted here.
     */
    public function preparedGroupSelection(string $mode): PreparedGroupSelection
    {
        DeliveryMode::assertValid($mode);
        $group     = $this->deliveryGroup();
        $store     = $this->groupSelectionStore();
        $selection = $store->get($group);
        if (null === $selection || ! hash_equals($mode, $selection->getMode())) {
            throw new InvalidArgumentException('Required prepared delivery group mode is missing.');
        }

        try {
            $selection->assertPaymentContext($this->pickupPaymentContextFingerprint());
            if (DeliveryMode::PICKUP === $mode) {
                $point = $selection->getPickupPoint();
                if (null === $point) {
                    throw new InvalidArgumentException('Prepared pickup group point is missing.');
                }
                $this->findById($point->getId());
            }
            foreach ($group->getLegs() as $leg) {
                $identity = $this->modeIdentity($leg, $mode);
                $storedSelection = $selection->getSelection($identity);
                if (
                    (DeliveryMode::PICKUP === $mode && null === $storedSelection)
                    || (DeliveryMode::COURIER === $mode && null !== $storedSelection)
                ) {
                    throw new InvalidArgumentException('Prepared delivery group selection is incomplete.');
                }
                $this->validateEvidence(
                    $identity,
                    $this->selectionPackage($identity)['package'],
                    $selection->getEvidence($identity),
                    $storedSelection,
                );
            }
        } catch (\Throwable $failure) {
            $store->remove();
            throw $failure;
        }

        return $selection;
    }

    /** @return array{bool, bool} */
    private function requiredItemServices(): array
    {
        $fittingRequired = false;
        $partialRefusalRequired = false;
        foreach (($this->preparationGroup ?? $this->deliveryGroup())->getLegs() as $leg) {
            $package = $leg->getPackage()->getPackage();
            $fittingRequired = $fittingRequired || $package->isFittingRequired();
            $partialRefusalRequired = $partialRefusalRequired || $package->isPartialRefusalRequired();
        }

        return [ $fittingRequired, $partialRefusalRequired ];
    }

    /** Hashes only bounded gateway identifiers; no token, PII or secret enters session state. */
    public function pickupPaymentContextFingerprint(): string
    {
        $gateways = $this->gatewayState();

        return hash(
            'sha256',
            CanonicalKey::encode([
                'checkout-payment-context-v3',
                $gateways['selected'] ?? '',
                CanonicalJson::encode($this->paymentMethods->toArray()),
            ]),
        );
    }

    /**
     * @param mixed $argument
     * @return mixed
     */
    public function configuredPickupPoints(string $operation, $argument)
    {
        $settings = (new WordPressOptionOnboardingSettingsStore())->read();
        $contour  = $settings['global']['contour'] ?? null;
        $merchantId = $settings['global']['merchant_id'] ?? null;
        if (
            SettingsSchema::VERSION !== ($settings['schema_version'] ?? null)
            || ! is_string($contour)
            || ! ContourRegistry::createDefault()->has($contour)
            || ! is_string($merchantId)
            || ! MerchantIdRequirement::isSatisfied($contour, $merchantId)
        ) {
            throw new InvalidArgumentException('Checkout provider configuration is unavailable.');
        }
        $token = (
            new SecretStore(new WordPressOptionSecretStorage(), SecretCipher::fromWordPress())
        )->reveal(SecretStore::DELIVERY_API_TOKEN);
        if (null === $token || '' === trim($token)) {
            throw new InvalidArgumentException('Checkout provider credential is unavailable.');
        }
        if ('detect' === $operation) {
            return (new WpLocationApi(new DeliveryApiConfiguration($contour, $token), new WpHttpTransport()))
                ->detectLocations($argument);
        }
        $api = new WpPickupPointApi(ContourRegistry::createDefault(), $contour, $token);

        if ('city_candidates' === $operation) {
            [$fitting, $refusal] = $this->requiredItemServices();
            return $api->cityCandidates(
                $argument,
                static function (PickupPoint $point) use ($contour, $fitting, $refusal): ?int {
                    if (
                        ! self::isPickupPointAllowedInContour($contour, $point)
                        || ! $point->supportsItemServices($fitting, $refusal)
                    ) {
                        return null;
                    }

                    return self::cityPickupPriority($point);
                },
            );
        }
        if ('search' === $operation) {
            return self::filterPickupPointsForContour($contour, $api->search($argument));
        }

        $point = $api->findById((string) $argument);
        if (! self::isPickupPointAllowedInContour($contour, $point)) {
            throw new InvalidArgumentException('The requested point is unavailable in the current delivery contour.');
        }

        return $point;
    }

    public static function isPickupPointAllowedInContour(string $contour, PickupPoint $point): bool
    {
        return ContourRegistry::TEST !== strtolower(trim($contour))
            || self::MARKET_PICKUP_OPERATOR === $point->getOperatorId();
    }

    public static function filterPickupPointsForContour(string $contour, PickupPointPage $page): PickupPointPage
    {
        return new PickupPointPage(
            array_values(
                array_filter($page->getPoints(), static function (PickupPoint $point) use ($contour): bool {
                    return self::isPickupPointAllowedInContour($contour, $point);
                }),
            ),
        );
    }

    /** @return array{map_enabled: bool, pickup_filters_enabled: bool} */
    public function checkoutPackageFeatures(PackageIdentity $identity): array
    {
        $settings = $this->instanceSettings($identity->getScope());

        return [
            'map_enabled'            => $settings->isMapEnabled(),
            'pickup_filters_enabled' => $settings->arePickupFiltersEnabled(),
        ];
    }

    public function mapsBrowserKey(): string
    {
        $settings = (new SettingsSchema(ContourRegistry::createDefault()))->normalize(
            (new WordPressOptionOnboardingSettingsStore())->read(),
        );

        return trim((string) $settings['global']['maps_browser_key']);
    }

    /**
     * Safe, mode-agnostic customer detail for one canonical group leg.
     *
     * @return array{label: string, products: string}
     */
    public function checkoutGroupLegDetails(
        PackageScope $scope,
        ?int $ordinal,
        ?int $total
    ): array {
        $matches  = [];
        $packages = $this->packages();
        $selected = $this->selectedShippingRates();
        foreach ($packages as $position => $package) {
            if (
                ! is_array($package)
                || ! isset($selected[ $position ])
                || ! $this->isYandexRateId($selected[ $position ])
            ) {
                continue;
            }
            $identity = $this->identities->create($package, $selected[ $position ]);
            if (! hash_equals($scope->toKey(), $identity->getScope()->toKey())) {
                continue;
            }
            $matches[] = $package;
        }
        if (1 !== count($matches)) {
            throw new InvalidArgumentException('The checkout group leg detail target is missing or ambiguous.');
        }

        $package = $matches[0];
        $name    = $this->safeCustomerLabel($package['package_name'] ?? null, 160);
        if ('' === $name) {
            $resolvedOrdinal = null === $ordinal ? 1 : $ordinal;
            $resolvedTotal   = null === $total ? 1 : $total;
            $name = sprintf(
                /* translators: 1: shipment number, 2: total shipment count. */
                __('Shipment %1$d of %2$d', 'yandex-delivery-for-woocommerce'),
                $resolvedOrdinal,
                $resolvedTotal,
            );
        }

        return [
            'label'    => $name,
            'products' => $this->packageProductSummary($package),
        ];
    }

    private function courierGroupSelection(
        CustomerDeliveryGroup $group,
        bool $persistAsCurrent
    ): PreparedGroupSelection {
        if ($persistAsCurrent) {
            try {
                return $this->preparedGroupSelection(DeliveryMode::COURIER);
            } catch (\Throwable $stale) {
            }
        }

        $offers    = [];
        $evidences = [];
        foreach ($group->getLegs() as $leg) {
            $identity = $this->modeIdentity($leg, DeliveryMode::COURIER);
            $package  = $this->selectionPackage($identity)['package'];
            $parts    = $this->produce($identity, DeliveryDestination::COURIER, null, $package);
            $evidence = PreparedEvidence::fromParts(
                $parts['quote'],
                $parts['resolved'],
                $parts['source_platform_station_id'],
                $parts['payment_decision'],
                $parts['instance_settings_revision'],
                PreparedDestination::courier(
                    $parts['package_input']->getDestination(),
                    $parts['request']->getDestinationFingerprint(),
                ),
                null,
                $parts['payment_gateway_id'],
                $parts['standalone_dropoff'],
            );
            $this->requestEvidence[ $identity->toKey() ] = $parts;
            $evidences[] = $evidence;
            $offers[]    = new ExactDeliveryLegOffer(
                $leg,
                DeliveryMode::COURIER,
                $parts['quote'],
                $parts['source_platform_station_id'],
            );
        }

        $aggregate = (new AggregateQuotePolicy())->aggregate(
            $group,
            DeliveryMode::COURIER,
            $offers,
        );
        $selection = PreparedGroupSelection::fromAggregate(
            $aggregate,
            null,
            $evidences,
            $this->pickupPaymentContextFingerprint(),
        );
        if ($persistAsCurrent) {
            $this->groupSelectionStore()->save($selection);
        }

        return $selection;
    }

    /** @param array<string, mixed> $package */
    private function packageProductSummary(array $package): string
    {
        $contents = $package['contents'] ?? null;
        if (! is_array($contents)) {
            return '';
        }
        $names = [];
        foreach ($contents as $item) {
            $product = is_array($item) ? ($item['data'] ?? null) : null;
            $name = is_object($product) && method_exists($product, 'get_name')
                ? $this->safeCustomerLabel($product->get_name(), 80)
                : '';
            if ('' !== $name) {
                $names[] = $name;
            }
        }
        if ([] === $names) {
            return '';
        }
        $visible = implode(', ', array_slice($names, 0, 2));
        $remaining = count($names) - 2;
        if (0 >= $remaining) {
            return $visible;
        }

        return sprintf(
            /* translators: 1: first product names, 2: number of additional products. */
            __('%1$s and %2$d more', 'yandex-delivery-for-woocommerce'),
            $visible,
            $remaining,
        );
    }

    /** @param mixed $value */
    private function safeCustomerLabel($value, int $limit): string
    {
        if (! is_string($value)) {
            return '';
        }
        $withoutActiveContent = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $value);
        $withoutTags = is_string($withoutActiveContent)
            ? preg_replace('/<[^>]*>/u', ' ', $withoutActiveContent)
            : null;
        $plain = is_string($withoutTags)
            ? preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $withoutTags)
            : null;
        $plain = is_string($plain) ? preg_replace('/\s+/u', ' ', trim($plain)) : null;
        if (! is_string($plain) || '' === $plain) {
            return '';
        }
        if (function_exists('mb_substr')) {
            return mb_substr($plain, 0, $limit, 'UTF-8');
        }

        $characters = preg_split('//u', $plain, -1, PREG_SPLIT_NO_EMPTY);
        if (! is_array($characters)) {
            return '';
        }

        return implode('', array_slice($characters, 0, $limit));
    }

    /**
     * @param array<string, mixed>|null $package
     * @return EvidenceParts
     */
    private function produce(
        PackageIdentity $identity,
        string $destinationType,
        ?string $pickupPointId,
        ?array $package = null,
        ?PaymentDecision $forcedPayment = null
    ): array {
        $package   = $package ?? $this->package($identity);
        $input     = $this->packageInput($package, $identity->getScope());
        $resolved  = $this->resolvedPackageInput($input);
        $address   = $input->getDestination()->toArray();
        $settings  = $this->instanceSettings($identity->getScope());
        $gateways  = $this->gatewayState();
        $payment   = $forcedPayment
            ?? $this->paymentDecision($settings, $input->getMerchandiseTotal(), $gateways);
        $warehouse = $this->deliverySource($package, $identity->getScope());
        $quoteGroup = null !== $this->preparationGroup
            ? $this->preparationGroup
            : $this->deliveryGroup();
        $result    = call_user_func(
            $this->quoteProducer,
            $identity,
            $resolved,
            $destinationType,
            $address,
            $pickupPointId,
            $payment,
            $settings,
            $input->getMerchandiseTotal(),
            $gateways['selected'],
            $gateways['online'],
            $warehouse,
            $quoteGroup->getFingerprint(),
        );
        if (
            ! is_array($result)
            || ! ($result['quote'] ?? null) instanceof QuoteSnapshot
            || ! ($result['request'] ?? null) instanceof QuoteRequest
        ) {
            throw new InvalidArgumentException('Checkout quote producer returned malformed evidence.');
        }
        $quote           = $result['quote'];
        $request         = $result['request'];
        $expectedOffer   = (new CheckoutOfferPolicy($settings, $this->paymentMethods))->evaluate(
            $quote->getRawPrice(),
            $input->getMerchandiseTotal(),
            null,
            $gateways['selected'],
            $gateways['online'],
            $payment,
        );
        $pricingEvidence = $quote->getPricingEvidence();
        $requests        = new QuoteRequestFactory();
        $clientPrice = PaymentDecision::CARD_ON_RECEIPT === $payment->getValue()
            ? $resolved->getDeclaredValue()
            : null;
        $expectedRequest = DeliveryDestination::PICKUP === $destinationType
            ? $requests->forPickup($warehouse, $resolved, (string) $pickupPointId, $payment, $clientPrice)
            : $requests->forCourier($warehouse, $resolved, $address, $payment, $clientPrice);
        if (
            ! hash_equals($identity->toKey(), $quote->getPackageIdentity()->toKey())
            || ! hash_equals($resolved->getFingerprint(), $quote->getFingerprint())
            || ! hash_equals($identity->getScope()->toKey(), $request->getScope()->toKey())
            || ! hash_equals($warehouse->getPlatformStationId(), $request->getSourcePlatformStationId())
            || ! hash_equals($destinationType, $request->getDestination()->getType())
            || ! hash_equals(
                $expectedRequest->getDestination()->getLocation(),
                $request->getDestination()->getLocation(),
            )
            || ! hash_equals($expectedRequest->getDestinationFingerprint(), $request->getDestinationFingerprint())
            || ! hash_equals($payment->getValue(), $request->getPaymentDecision()->getValue())
            || ! $expectedRequest->getDeclaredValue()->equals($request->getDeclaredValue())
            || ! $expectedRequest->getClientPrice()->equals($request->getClientPrice())
            || ! $quote->getAdjustedPrice()->equals($expectedOffer->getPreTaxDeliveryPrice())
            || null === $pricingEvidence
            || ! hash_equals(
                CanonicalJson::encode($expectedOffer->getPricingEvidence()),
                CanonicalJson::encode($pricingEvidence),
            )
            || $quote->isExpiredAt($this->clock->now())
        ) {
            throw new InvalidArgumentException('Checkout quote producer returned inexact evidence.');
        }

        return [
            'resolved'                   => $resolved,
            'quote'                      => $quote,
            'request'                    => $request,
            'address_location'           => QuoteRequestFactory::destinationAddressFingerprint($address),
            'source_platform_station_id' => $request->getSourcePlatformStationId(),
            'standalone_dropoff' => $warehouse->isStandaloneDropoff(),
            'payment_decision'           => $payment,
            'payment_gateway_id'         => $gateways['selected'],
            'instance_settings_revision' => $settings->getRevision(),
            'package_input'               => $input,
        ];
    }

    /**
     * @param array<string, mixed> $address
     * @param string[] $knownOnlineGatewayIds
     * @return array{quote: QuoteSnapshot, request: QuoteRequest}
     */
    private function providerQuote(
        PackageIdentity $identity,
        ResolvedPackageSnapshot $resolved,
        string $destinationType,
        array $address,
        ?string $pickupPointId,
        PaymentDecision $paymentDecision,
        CheckoutInstanceSettings $instanceSettings,
        MoneyRUB $packageMerchandiseTotal,
        ?string $selectedGatewayId,
        array $knownOnlineGatewayIds,
        WarehouseContext $warehouse,
        string $groupRevision
    ): array {
        if (1 !== preg_match('/^[a-f0-9]{64}$/', $groupRevision)) {
            throw new InvalidArgumentException('Checkout quote group revision is invalid.');
        }
        $settings = (new SettingsSchema(ContourRegistry::createDefault()))->normalize(
            (new WordPressOptionOnboardingSettingsStore())->read(),
        );
        $merchantContextAvailable = MerchantIdRequirement::isSatisfied(
            $settings['global']['contour'],
            $settings['global']['merchant_id'],
        );
        if (! $merchantContextAvailable) {
            throw new InvalidArgumentException('Verified Yandex Delivery connection settings are unavailable.');
        }

        $policy   = new CheckoutOfferPolicy($instanceSettings, $this->paymentMethods);
        $decision = $policy->evaluate(
            MoneyRUB::zero(),
            $packageMerchandiseTotal,
            null,
            $selectedGatewayId,
            $knownOnlineGatewayIds,
            $paymentDecision,
        )->getPaymentDecision();
        if (! hash_equals($decision->getValue(), $paymentDecision->getValue())) {
            throw new InvalidArgumentException('Checkout payment decision drifted before the provider request.');
        }

        $requests    = new QuoteRequestFactory();
        $clientPrice = PaymentDecision::CARD_ON_RECEIPT === $paymentDecision->getValue()
            ? $resolved->getDeclaredValue()
            : null;
        if (DeliveryDestination::COURIER === $destinationType) {
            $request = $requests->forCourier($warehouse, $resolved, $address, $paymentDecision, $clientPrice);
        } elseif (
            DeliveryDestination::PICKUP === $destinationType
            && null !== $pickupPointId
            && '' !== trim($pickupPointId)
        ) {
            $request = $requests->forPickup($warehouse, $resolved, $pickupPointId, $paymentDecision, $clientPrice);
        } else {
            throw new InvalidArgumentException('An exact checkout destination is required.');
        }

        $configuration = $this->apiConfiguration($settings);
        $fetch         = new FetchDeliveryQuote(new WpHttpYandexClient($configuration));
        $cacheKey      = QuoteCacheKey::forRawQuote(
            $this->orderCacheIdentity ?? $this->customerCacheIdentity(),
            $configuration->getAccountFingerprint(),
            function_exists('get_current_blog_id') ? (string) get_current_blog_id() : '1',
            $configuration->getEnvironment(),
            'pricing-calculator-v1',
            $request->getSourcePlatformStationId(),
            $identity->toKey() . ':' . $resolved->getFingerprint() . ':' . $paymentDecision->getValue(),
            $request->getDestinationFingerprint(),
            $groupRevision,
        );
        $rawCache      = new RawQuoteCache(
            new WordPressQuoteCache(300),
            new QuoteConcurrencyGuard(
                new WpAdvisoryLock(),
                2,
                $configuration->getEnvironment() . ':' . $configuration->getAccountFingerprint(),
            ),
        );
        $fetchSnapshot = static function () use ($fetch, $request, $identity, $resolved): QuoteSnapshot {
            $raw = $fetch->fetch($request);

            return new QuoteSnapshot(
                $raw->getQuoteId(),
                $identity,
                $raw->getRawPrice(),
                $raw->getRawPrice(),
                $resolved->getFingerprint(),
                'raw-rate:' . $raw->getRateId(),
                $raw->getExpiresAt(),
                $raw->getDeliveryDays(),
            );
        };
        $rawSnapshot   = $rawCache->getOrFetch(
            $cacheKey,
            $fetchSnapshot,
            new QuoteConcurrencyGuard(new WpAdvisoryLock(), 1, 'raw-key:' . $cacheKey->getValue()),
        );
        if (! $this->validRawSnapshot($rawSnapshot, $identity, $resolved)) {
            $rawCache->invalidate($cacheKey);
            $rawSnapshot = $rawCache->getOrFetch(
                $cacheKey,
                $fetchSnapshot,
                new QuoteConcurrencyGuard(new WpAdvisoryLock(), 1, 'raw-key:' . $cacheKey->getValue()),
            );
        }
        if (! $this->validRawSnapshot($rawSnapshot, $identity, $resolved)) {
            throw new InvalidArgumentException('Cached checkout quote evidence is invalid.');
        }
        $raw = new DeliveryQuote(
            $rawSnapshot->getQuoteId(),
            substr($rawSnapshot->getPricingPolicyRevision(), strlen('raw-rate:')),
            $rawSnapshot->getRawPrice(),
            $rawSnapshot->getExpiresAt(),
            $rawSnapshot->getEstimatedDeliveryDays(),
        );
        $offer = $policy->evaluate(
            $raw->getRawPrice(),
            $packageMerchandiseTotal,
            $raw->getDeliveryDays(),
            $selectedGatewayId,
            $knownOnlineGatewayIds,
            $paymentDecision,
        );
        if (! hash_equals($offer->getPaymentDecision()->getValue(), $paymentDecision->getValue())) {
            throw new InvalidArgumentException('Checkout payment decision drifted after the provider response.');
        }

        return [
            'quote' => new QuoteSnapshot(
                $raw->getQuoteId(),
                $identity,
                $raw->getRawPrice(),
                $offer->getPreTaxDeliveryPrice(),
                $resolved->getFingerprint(),
                $offer->getSettingsRevision() . ':raw-rate:' . $raw->getRateId(),
                $raw->getExpiresAt(),
                $offer->getAdjustedDeliveryDays(),
                $offer->getPricingEvidence(),
            ),
            'request' => $request,
        ];
    }

    private function validRawSnapshot(
        QuoteSnapshot $snapshot,
        PackageIdentity $identity,
        ResolvedPackageSnapshot $resolved
    ): bool {
        return hash_equals($identity->toKey(), $snapshot->getPackageIdentity()->toKey())
            && hash_equals($resolved->getFingerprint(), $snapshot->getFingerprint())
            && 0 === strpos($snapshot->getPricingPolicyRevision(), 'raw-rate:')
            && '' !== substr($snapshot->getPricingPolicyRevision(), strlen('raw-rate:'))
            && $snapshot->getRawPrice()->equals($snapshot->getAdjustedPrice())
            && ! $snapshot->isExpiredAt(new DateTimeImmutable('now'));
    }

    /** @param array<string, mixed> $settings */
    private function apiConfiguration(array $settings): DeliveryApiConfiguration
    {
        $token = (new SecretStore(new WordPressOptionSecretStorage(), SecretCipher::fromWordPress()))
            ->reveal(SecretStore::DELIVERY_API_TOKEN);
        if (null === $token || '' === trim($token)) {
            throw new InvalidArgumentException('Yandex Delivery checkout credential is unavailable.');
        }

        return new DeliveryApiConfiguration($settings['global']['contour'], $token);
    }

    private function customerCacheIdentity(): string
    {
        if (! function_exists('WC')) {
            throw new InvalidArgumentException('WooCommerce checkout session is unavailable.');
        }
        $wc = WC();
        if (
            ! is_object($wc)
            || ! isset($wc->session)
            || ! is_object($wc->session)
            || ! method_exists($wc->session, 'get_customer_id')
        ) {
            throw new InvalidArgumentException('WooCommerce checkout session is unavailable.');
        }
        $customer = trim((string) $wc->session->get_customer_id());
        if ('' === $customer) {
            throw new InvalidArgumentException('WooCommerce checkout customer is unavailable.');
        }

        return 'customer:' . hash('sha256', $customer);
    }

    /**
     * @param array<string, mixed> $package
     * @return EvidenceParts
     */
    private function validateEvidence(
        PackageIdentity $identity,
        array $package,
        PreparedEvidence $evidence,
        ?SelectionSnapshot $selection
    ): array {
        $payload      = $evidence->payload();
        $quote        = QuoteSnapshot::fromEvidence($payload['quote']);
        $resolved     = (new ResolvedPackageSnapshotCodec())->decode($payload['resolved']);
        $currentInput = $this->packageInput($package, $identity->getScope());
        $current      = $this->resolvedPackageInput($currentInput);
        $address      = $currentInput->getDestination()->toArray();
        $location = $currentInput->getDestination()->toProviderLine();
        $settings = $this->instanceSettings($identity->getScope());
        $gateways = $this->gatewayState();
        $type     = $this->isPickupIdentity($identity) ? DeliveryDestination::PICKUP : DeliveryDestination::COURIER;
        $payment  = DeliveryDestination::PICKUP === $type
            ? (new PickupGroupPaymentPolicy())->decide($this->deliveryGroup(), $this)
            : $this->paymentDecision($settings, $currentInput->getMerchandiseTotal(), $gateways);
        $pricing  = (new CheckoutOfferPolicy($settings, $this->paymentMethods))->evaluate(
            $quote->getRawPrice(),
            $currentInput->getMerchandiseTotal(),
            null,
            $gateways['selected'],
            $gateways['online'],
            $payment,
        );
        if (
            ! hash_equals($identity->toKey(), $quote->getPackageIdentity()->toKey())
            || $quote->isExpiredAt($this->clock->now())
            || ! hash_equals(
                CanonicalJson::encode((new ResolvedPackageSnapshotCodec())->encode($current)),
                CanonicalJson::encode($payload['resolved']),
            )
            || ! hash_equals($type, (string) $payload['destination']['type'])
            || ! hash_equals($settings->getRevision(), (string) $payload['instance_settings_revision'])
            || ! hash_equals($payment->getValue(), (string) $payload['payment_decision'])
            || ($payload['payment_gateway_id'] ?? null) !== $gateways['selected']
            || ! $quote->getAdjustedPrice()->equals($pricing->getPreTaxDeliveryPrice())
            || null === $quote->getPricingEvidence()
            || ! hash_equals(
                CanonicalJson::encode($pricing->getPricingEvidence()),
                CanonicalJson::encode($quote->getPricingEvidence()),
            )
        ) {
            throw new InvalidArgumentException('Prepared checkout evidence drifted from the active package.');
        }
        $storedSource = (string) $payload['source'];
        $warehouse    = $this->deliverySource($package, $identity->getScope());
        $standaloneDropoff = $evidence->isStandaloneDropoff();
        if (
            ! hash_equals($warehouse->getPlatformStationId(), $storedSource)
            || (null !== $standaloneDropoff && $standaloneDropoff !== $warehouse->isStandaloneDropoff())
        ) {
            throw new InvalidArgumentException('Prepared checkout source has drifted.');
        }
        $requests     = new QuoteRequestFactory();
        $clientPrice  = PaymentDecision::CARD_ON_RECEIPT === $payment->getValue() ? $current->getDeclaredValue() : null;
        if (DeliveryDestination::PICKUP === $type) {
            if (null === $selection || ! is_array($payload['selection'])) {
                throw new InvalidArgumentException('Prepared pickup selection is unavailable.');
            }
            $this->assertSelection($identity, $quote, $selection, $payload['selection']);
            $location = $selection->getPickupPoint()->getId();
            $request = $requests->forPickup(
                $warehouse,
                $current,
                $selection->getPickupPoint()->getId(),
                $payment,
                $clientPrice,
            );
            $destination = PreparedDestination::pickup(
                $selection,
                $request->getDestinationFingerprint(),
                $currentInput->getDestination(),
            );
        } else {
            if (null !== $selection || null !== $payload['selection']) {
                throw new InvalidArgumentException('Courier evidence cannot contain pickup selection.');
            }
            $request = $requests->forCourier($warehouse, $current, $address, $payment, $clientPrice);
            $destination = PreparedDestination::courier(
                $currentInput->getDestination(),
                $request->getDestinationFingerprint(),
            );
        }
        if (
            ! hash_equals($location, (string) $payload['destination']['location'])
            || ! hash_equals(
                $request->getDestinationFingerprint(),
                (string) $payload['destination']['request_destination_fingerprint'],
            )
            || ! hash_equals(
                CanonicalJson::encode($destination->destinationEvidence()),
                CanonicalJson::encode($payload['destination']),
            )
        ) {
            throw new InvalidArgumentException('Prepared checkout destination has drifted.');
        }

        return [
            'resolved'                   => $resolved,
            'quote'                      => $quote,
            'request'                    => $request,
            'address_location'           => $location,
            'source_platform_station_id' => $storedSource,
            'standalone_dropoff' => $warehouse->isStandaloneDropoff(),
            'payment_decision'           => $payment,
            'payment_gateway_id'         => $gateways['selected'],
            'instance_settings_revision' => $settings->getRevision(),
            'package_input'               => $currentInput,
        ];
    }

    /** @param array<string, mixed> $payload */
    private function assertSelection(
        PackageIdentity $identity,
        QuoteSnapshot $quote,
        SelectionSnapshot $selection,
        array $payload
    ): void {
        $expiry = new DateTimeImmutable((string) $payload['expires_at']);
        if (
            ! hash_equals($identity->toKey(), $selection->getPackageIdentity()->toKey())
            || ! hash_equals($selection->getPickupPoint()->getId(), (string) $payload['pickup_point_id'])
            || ! hash_equals($quote->getQuoteId(), $selection->getQuoteId())
            || ! hash_equals($quote->getFingerprint(), $selection->getFingerprint())
            || ! hash_equals($selection->getQuoteId(), (string) $payload['quote_id'])
            || ! hash_equals($selection->getFingerprint(), (string) $payload['fingerprint'])
            || $selection->getExpiresAt()->getTimestamp() !== $expiry->getTimestamp()
            || $selection->getExpiresAt() <= $this->clock->now()
        ) {
            throw new InvalidArgumentException('Prepared pickup selection has drifted.');
        }
    }

    /** @param array<string, mixed> $package */
    private function identityFor(array $package, string $rateId): PackageIdentity
    {
        if (! $this->isYandexRateId($rateId)) {
            throw new InvalidArgumentException('The selected shipping rate is not owned by Yandex Delivery.');
        }

        return $this->identities->create($package, $rateId);
    }

    private function modeIdentity(DeliveryLeg $leg, string $mode): PackageIdentity
    {
        DeliveryMode::assertValid($mode);
        $instanceId = (int) $leg->getScope()->getShippingMethodInstanceId();

        return new PackageIdentity(
            $leg->getScope(),
            DeliveryMode::COURIER === $mode
                ? RateIds::courierRateId($instanceId)
                : RateIds::pickupRateId($instanceId),
        );
    }

    private function selectedGroupMode(CustomerDeliveryGroup $group): string
    {
        $identities = $this->groupIdentities();
        if (count($identities) !== $group->getLegCount()) {
            throw new InvalidArgumentException('Current Yandex Delivery group membership is incomplete.');
        }

        $ownerScope = $group->getCanonicalOwner()->getScope()->toKey();
        $ownerMode  = null;
        foreach ($identities as $identity) {
            if (! hash_equals($ownerScope, $identity->getScope()->toKey())) {
                continue;
            }
            $ownerMode = $this->isPickupIdentity($identity)
                ? DeliveryMode::PICKUP
                : DeliveryMode::COURIER;
        }
        if (null === $ownerMode || ! $group->getAvailability()->isAvailable($ownerMode)) {
            throw new InvalidArgumentException('The selected owner rate is unavailable for the delivery group.');
        }
        $this->synchronizeChosenGroupRates($group, $ownerMode);

        return $ownerMode;
    }

    private function synchronizeChosenGroupRates(CustomerDeliveryGroup $group, string $mode): void
    {
        DeliveryMode::assertValid($mode);
        $packages = $this->packages();
        $selected = $this->selectedShippingRates();
        $updates  = $selected;
        $changed  = [];
        foreach ($group->getLegs() as $leg) {
            $matches = [];
            foreach ($packages as $position => $package) {
                if (
                    ! is_array($package)
                    || ! array_key_exists($position, $selected)
                    || ! $this->isYandexRateId($selected[ $position ])
                    || ! hash_equals(
                        $leg->getScope()->getPackageKey(),
                        $this->identities->getPackageKey($package),
                    )
                ) {
                    continue;
                }
                $matches[] = $position;
            }
            if (1 !== count($matches)) {
                throw new InvalidArgumentException('A Yandex delivery group leg is missing or ambiguous.');
            }
            $position = $matches[0];
            $rateId = DeliveryMode::PICKUP === $mode
                ? RateIds::pickupRateId((int) $leg->getScope()->getShippingMethodInstanceId())
                : RateIds::courierRateId((int) $leg->getScope()->getShippingMethodInstanceId());
            if (! hash_equals($updates[ $position ], $rateId)) {
                $updates[ $position ] = $rateId;
                $changed[] = $position;
            }
        }
        if ([] === $changed) {
            return;
        }

        $session = $this->session();
        $session->set('chosen_shipping_methods', $updates);
        if ($session->get('chosen_shipping_methods', null) !== $updates) {
            throw new InvalidArgumentException('WooCommerce delivery group selection could not be synchronized.');
        }
        foreach ($changed as $position) {
            $key = 'shipping_for_package_' . $position;
            unset($session->{$key});
        }
    }

    private function assertGroupContainsScope(CustomerDeliveryGroup $group, PackageScope $scope): void
    {
        $this->groupLeg($group, $scope);
    }

    private function groupLeg(CustomerDeliveryGroup $group, PackageScope $scope): DeliveryLeg
    {
        $matches = [];
        foreach ($group->getLegs() as $leg) {
            if (hash_equals($scope->toKey(), $leg->getScope()->toKey())) {
                $matches[] = $leg;
            }
        }
        if (1 !== count($matches)) {
            throw new InvalidArgumentException('The Woo package is not an exact member of the delivery group.');
        }

        return $matches[0];
    }

    private function currentGroupLeg(DeliveryLeg $claimed): DeliveryLeg
    {
        $matches = [];
        foreach (($this->preparationGroup ?? $this->deliveryGroup())->getLegs() as $leg) {
            if (hash_equals($claimed->getCanonicalKey(), $leg->getCanonicalKey())) {
                $matches[] = $leg;
            }
        }
        if (
            1 !== count($matches)
            || ! hash_equals($claimed->getFingerprint(), $matches[0]->getFingerprint())
        ) {
            throw new InvalidArgumentException('The delivery leg is stale or unavailable in the current group.');
        }

        return $matches[0];
    }

    /** @return array<string, mixed> */
    private function package(PackageIdentity $identity): array
    {
        if (
            $this->selectionTarget
            && null !== $this->claimed
            && hash_equals($this->claimed->toKey(), $identity->toKey())
        ) {
            $match = $this->selectionPackage($identity);

            return $match['package'];
        }
        $matches = [];
        $selected = $this->selectedShippingRates();
        foreach ($this->packages() as $position => $package) {
            if (
                ! is_array($package)
                || ! hash_equals($this->identities->getPackageKey($package), $identity->getScope()->getPackageKey())
            ) {
                continue;
            }
            $current = $selected[ $position ] ?? null;
            if (! is_string($current) || ! hash_equals($current, $identity->getSelectedRateId())) {
                continue;
            }
            try {
                $this->assertRatePresent($package, $current);
            } catch (\Throwable $missingRate) {
                if (
                    ! $this->hasPreparedGroupIdentity($identity)
                    && ! $this->isCachedGroupScope($identity->getScope())
                ) {
                    throw $missingRate;
                }
            }
            $matches[] = $package;
        }
        if (1 !== count($matches)) {
            throw new InvalidArgumentException('The claimed Yandex shipping package is missing or ambiguous.');
        }

        return $matches[0];
    }

    /** @return array<string, mixed> Raw current package for mode-agnostic group construction. */
    private function groupPackage(PackageIdentity $identity): array
    {
        $matches  = [];
        $selected = $this->selectedShippingRates();
        foreach ($this->packages() as $position => $package) {
            if (! is_array($package) || ! isset($selected[ $position ])) {
                continue;
            }
            $currentRate = $selected[ $position ];
            if (! $this->isYandexRateId($currentRate)) {
                continue;
            }
            $current = $this->identities->create($package, $currentRate);
            if (
                hash_equals($identity->getScope()->toKey(), $current->getScope()->toKey())
                && hash_equals($identity->getSelectedRateId(), $current->getSelectedRateId())
            ) {
                $matches[] = $package;
            }
        }
        if (1 !== count($matches)) {
            throw new InvalidArgumentException('The delivery group package is missing or ambiguous.');
        }

        return $matches[0];
    }

    /** @return array{position: int|string, package: array<string, mixed>} */
    private function selectionPackage(PackageIdentity $identity): array
    {
        $matches          = [];
        $selected         = $this->selectedShippingRates();
        $expectedInstance = $identity->getScope()->getShippingMethodInstanceId();
        foreach ($this->packages() as $position => $package) {
            if (
                ! is_array($package)
                || ! hash_equals($this->identities->getPackageKey($package), $identity->getScope()->getPackageKey())
            ) {
                continue;
            }
            $current = $selected[ $position ] ?? null;
            if (! is_string($current) || ! $this->isYandexRateId($current)) {
                if ($this->isPreparationGroupScope($identity->getScope())) {
                    $matches[] = [
                        'position' => $position,
                        'package'  => $package,
                    ];
                }
                continue;
            }
            $currentIdentity = $this->identities->create($package, $current);
            if (! hash_equals($expectedInstance, $currentIdentity->getScope()->getShippingMethodInstanceId())) {
                continue;
            }
            try {
                $this->assertRatePresent($package, $current);
            } catch (\Throwable $missingRate) {
                if (
                    ! $this->hasPreparedGroupIdentity($currentIdentity)
                    && ! $this->isCachedGroupScope($currentIdentity->getScope())
                    && ! $this->isPreparationGroupScope($currentIdentity->getScope())
                ) {
                    throw $missingRate;
                }
            }
            $matches[] = [
                'position' => $position,
                'package'  => $package,
            ];
        }
        if (1 !== count($matches)) {
            throw new InvalidArgumentException('The pickup selection package is missing or ambiguous.');
        }

        return $matches[0];
    }


    /** @param array<string, mixed> $package */
    private function assertRatePresent(array $package, string $rateId): void
    {
        $rates = $package['rates'] ?? null;
        if (! is_array($rates)) {
            throw new InvalidArgumentException('The selected shipping rate is absent from its package.');
        }
        $matches = 0;
        foreach ($rates as $key => $rate) {
            $current = is_string($key) ? $key : '';
            if (is_object($rate) && method_exists($rate, 'get_id')) {
                $current = (string) $rate->get_id();
            } elseif (is_array($rate) && is_string($rate['id'] ?? null)) {
                $current = $rate['id'];
            }
            if (hash_equals($rateId, $current)) {
                ++$matches;
            }
        }
        if (1 !== $matches) {
            throw new InvalidArgumentException('The selected shipping rate is missing or ambiguous in its package.');
        }
    }

    private function hasPreparedGroupIdentity(PackageIdentity $identity): bool
    {
        $payload = $this->session()->get(WooSessionGroupSelectionStore::KEY, null);
        if (! is_array($payload)) {
            return false;
        }
        try {
            $selection = (new PreparedGroupSelectionCodec())->decode($payload);
            $expectedMode = $this->isPickupIdentity($identity)
                ? DeliveryMode::PICKUP
                : DeliveryMode::COURIER;
            if (! hash_equals($expectedMode, $selection->getMode())) {
                return false;
            }
            $selection->getEvidence($identity);

            return true;
        } catch (\Throwable $failure) {
            return false;
        }
    }

    private function isCachedGroupScope(PackageScope $scope): bool
    {
        if (null === $this->deliveryGroup) {
            return false;
        }
        foreach ($this->deliveryGroup->getLegs() as $leg) {
            if (hash_equals($scope->toKey(), $leg->getScope()->toKey())) {
                return true;
            }
        }

        return false;
    }

    private function isPreparationGroupScope(PackageScope $scope): bool
    {
        if (null === $this->preparationGroup) {
            return false;
        }
        foreach ($this->preparationGroup->getLegs() as $leg) {
            if (hash_equals($scope->toKey(), $leg->getScope()->toKey())) {
                return true;
            }
        }

        return false;
    }

    private function isYandexRateId(string $rateId): bool
    {
        return 1 === preg_match('/^yandex_delivery_(?:courier|pickup):(?:0|[1-9][0-9]*)$/', $rateId);
    }

    private function isPickupIdentity(PackageIdentity $identity): bool
    {
        return hash_equals(
            RateIds::pickupRateId((int) $identity->getScope()->getShippingMethodInstanceId()),
            $identity->getSelectedRateId(),
        );
    }

    private function assertIdentityEnabled(PackageIdentity $identity): void
    {
        $settings = $this->instanceSettings($identity->getScope());
        $enabled = $this->isPickupIdentity($identity)
            ? $settings->isPickupEnabled()
            : $settings->isCourierEnabled();
        if (! $enabled) {
            throw new InvalidArgumentException(
                'The selected delivery type is disabled for this shipping-method instance.',
            );
        }
    }

    private function requiredClaim(): PackageIdentity
    {
        if (null === $this->claimed) {
            throw new InvalidArgumentException('No checkout package was claimed.');
        }

        return $this->claimed;
    }

    /** @param array<string, mixed> $package */
    private function packageInput(array $package, PackageScope $scope): CheckoutPackageInput
    {
        $weightUnit    = function_exists('get_option') ? (string) get_option('woocommerce_weight_unit', 'kg') : 'kg';
        $dimensionUnit = function_exists('get_option') ? (string) get_option('woocommerce_dimension_unit', 'cm') : 'cm';
        $instanceId = $scope->getShippingMethodInstanceId();
        $fallback = call_user_func($this->productFallbackSource, $instanceId);
        if (! is_array($fallback)) {
            throw new InvalidArgumentException('Product physical fallback configuration is invalid.');
        }
        $itemServices = call_user_func($this->itemServicesSource, $instanceId);
        if (
            ! is_array($itemServices)
            || [ 'fitting', 'particular_items_refuse' ] !== array_keys($itemServices)
            || ! is_bool($itemServices['fitting'])
            || ! is_bool($itemServices['particular_items_refuse'])
        ) {
            throw new InvalidArgumentException('Item-services configuration is invalid.');
        }
        return (new WooPackageInputFactory(
            $weightUnit,
            $dimensionUnit,
            $fallback,
            $itemServices['fitting'],
            $itemServices['particular_items_refuse'],
        ))->create($package, $scope);
    }

    private function resolvedPackageInput(CheckoutPackageInput $input): ResolvedPackageSnapshot
    {
        $mapped   = $input->getPackage();
        $scope    = $input->getScope();
        $fallback      = null;
        foreach ($mapped->getItems() as $item) {
            if (! $item->isShippable()) {
                continue;
            }
            if (null === $item->getParcel()) {
                throw new InvalidArgumentException(
                    'Every shippable checkout item requires exact dimensions and weight.',
                );
            }
            $fallback = $fallback ?? $item->getParcel();
        }
        if (! $fallback instanceof Parcel) {
            throw new InvalidArgumentException('The shipping package contains no physical items.');
        }
        $manual = null === $this->orderPlan ? null : ($this->orderPlan)($scope, $mapped);
        $plan = $manual ?? (new AutomaticPlacePlanFactory($fallback))->create(
            $mapped,
            $scope->getPackageKey(),
            $this->instanceSettings($scope)->shouldCombineOrderItems(),
        );

        return (new ResolvedPackageSnapshotFactory())->create(
            $scope,
            $mapped,
            $plan,
            [ 'source' => 'woocommerce_checkout', 'measurement_rounding' => 'ceil' ],
        );
    }

    /** @param array<string, mixed> $package */
    private function resolvedPackage(array $package, PackageScope $scope): ResolvedPackageSnapshot
    {
        return $this->resolvedPackageInput($this->packageInput($package, $scope));
    }

    /** @param array{selected: ?string, online: string[]} $gateways */
    private function paymentDecision(
        CheckoutInstanceSettings $settings,
        MoneyRUB $packageMerchandiseTotal,
        array $gateways
    ): PaymentDecision {
        return (new CheckoutOfferPolicy($settings, $this->paymentMethods))->evaluate(
            MoneyRUB::zero(),
            $packageMerchandiseTotal,
            null,
            $gateways['selected'],
            $gateways['online'],
        )->getPaymentDecision();
    }

    private function instanceSettings(PackageScope $scope): CheckoutInstanceSettings
    {
        $settings = call_user_func(
            $this->instanceSettingsSource,
            $scope->getShippingMethodInstanceId(),
        );
        if (! $settings instanceof CheckoutInstanceSettings) {
            throw new InvalidArgumentException('Checkout instance settings source returned malformed data.');
        }

        return $settings;
    }

    /** @param array<string, mixed> $package */
    private function deliverySource(array $package, PackageScope $scope): WarehouseContext
    {
        $source = call_user_func($this->deliverySourceResolver, $package, $scope);
        if (! $source instanceof WarehouseContext) {
            throw new InvalidArgumentException('Checkout delivery source resolver returned malformed data.');
        }

        return $source;
    }

    /** @param array<string, mixed> $package */
    private function wordPressDeliverySource(array $package, PackageScope $scope): WarehouseContext
    {
        global $wpdb;
        if (! is_object($wpdb)) {
            throw new InvalidArgumentException('The warehouse repository is unavailable.');
        }
        /** @var \wpdb $wpdb */

        $hint       = (new WordPressDeliverySourceHint())->forPackage($package, $scope);
        $repository = new DatabaseWarehouseRepository($wpdb, null, null, new WpLock());

        return (new HandoffSettings())->deliverySource($repository, $hint);
    }

    /** @return array{selected: ?string, online: string[]} */
    private function gatewayState(): array
    {
        $state = call_user_func($this->gatewayStateSource);
        if (
            ! is_array($state)
            || [ 'selected', 'online' ] !== array_keys($state)
            || (null !== $state['selected'] && ! is_string($state['selected']))
            || ! is_array($state['online'])
        ) {
            throw new InvalidArgumentException('WooCommerce payment gateway state is malformed.');
        }
        foreach ($state['online'] as $gatewayId) {
            if (! is_string($gatewayId) || '' === trim($gatewayId)) {
                throw new InvalidArgumentException('WooCommerce online gateway identity is malformed.');
            }
        }

        return [
            'selected' => null === $state['selected'] || '' === trim($state['selected'])
                ? null
                : trim($state['selected']),
            'online'   => array_values(array_unique(array_map('trim', $state['online']))),
        ];
    }

    /** @return array{selected: ?string, online: string[]} */
    private function wooGatewayState(): array
    {
        $selected = trim((string) $this->session()->get('chosen_payment_method', ''));
        $online   = [];
        if (function_exists('WC')) {
            $wc = WC();
            if (is_object($wc) && method_exists($wc, 'payment_gateways')) {
                $registry = $wc->payment_gateways();
                $gateways = is_object($registry) && method_exists($registry, 'get_available_payment_gateways')
                    ? $registry->get_available_payment_gateways()
                    : [];
                if (is_array($gateways)) {
                    foreach ($gateways as $key => $gateway) {
                        $gatewayId = is_string($key) ? $key : '';
                        if (is_object($gateway) && method_exists($gateway, 'get_id')) {
                            $gatewayId = (string) $gateway->get_id();
                        } elseif (is_object($gateway) && isset($gateway->id) && is_scalar($gateway->id)) {
                            $gatewayId = (string) $gateway->id;
                        }
                        if ('' !== $gatewayId && ! in_array($gatewayId, [ 'cod', 'bacs', 'cheque' ], true)) {
                            $online[] = $gatewayId;
                        }
                    }
                }
            }
        }
        if (function_exists('apply_filters')) {
            $filtered = apply_filters('yandex_delivery_checkout_online_gateway_ids', $online);
            if (is_array($filtered)) {
                $online = $filtered;
            }
        }

        return [
            'selected' => '' === $selected ? null : $selected,
            'online'   => $online,
        ];
    }

    private function groupSelectionStore(): WooSessionGroupSelectionStore
    {
        return new WooSessionGroupSelectionStore(
            $this->session(),
            $this->clock,
            new PreparedGroupSelectionCodec(),
        );
    }

    private function session(): \WC_Session
    {
        $session = call_user_func($this->sessionSource);
        if (! $session instanceof \WC_Session) {
            throw new InvalidArgumentException('WooCommerce session is unavailable.');
        }

        return $session;
    }

    /** @return array<mixed> */
    private function packages(): array
    {
        $packages = call_user_func($this->packageSource);

        return is_array($packages) ? $packages : [];
    }

    /** @return array<mixed> */
    private function calculatedPackages(): array
    {
        $packages = call_user_func($this->calculatedPackageSource);

        return is_array($packages) ? $packages : [];
    }

    /** @return array<int|string, string> */
    private function selectedShippingRates(): array
    {
        $rates = call_user_func($this->shippingStateSource);
        if (! is_array($rates)) {
            throw new InvalidArgumentException('The current cart shipping selection is unavailable.');
        }
        $selected = [];
        foreach ($rates as $position => $rate) {
            // WooCommerce uses literal false placeholders while Store API is
            // hydrating a cart before its shipping rates have been chosen.
            // They mean "not selected yet", not a malformed customer value.
            if (false === $rate || null === $rate || '' === $rate) {
                continue;
            }
            $id = $this->shippingRateId($rate);
            if (null === $id) {
                throw new InvalidArgumentException('The current cart shipping selection is malformed.');
            }
            $selected[ $position ] = $id;
        }

        return $selected;
    }

    /** @return array<mixed> */
    private function wooPackages(): array
    {
        if (! function_exists('WC')) {
            return [];
        }
        $wc = WC();
        if (! is_object($wc)) {
            return [];
        }
        // WC_Shipping builds its calculated package list one package at a
        // time. During that loop get_packages() is therefore a partial view;
        // the cart remains the authoritative complete raw snapshot used to
        // form one customer delivery group.
        if (isset($wc->cart) && is_object($wc->cart) && method_exists($wc->cart, 'get_shipping_packages')) {
            $packages = $wc->cart->get_shipping_packages();
            if (is_array($packages) && [] !== $packages) {
                return $packages;
            }
        }
        if (method_exists($wc, 'shipping')) {
            $shipping = $wc->shipping();
            if (is_object($shipping) && method_exists($shipping, 'get_packages')) {
                $packages = $shipping->get_packages();
                if (is_array($packages) && [] !== $packages) {
                    return $packages;
                }
            }
        }

        return [];
    }

    /** @return array<mixed> */
    private function wooCalculatedPackages(): array
    {
        if (! function_exists('WC')) {
            return [];
        }
        $wc = WC();
        if (! is_object($wc) || ! method_exists($wc, 'shipping')) {
            return [];
        }
        $shipping = $wc->shipping();
        if (! is_object($shipping) || ! method_exists($shipping, 'get_packages')) {
            return [];
        }
        $packages = $shipping->get_packages();

        return is_array($packages) ? $packages : [];
    }

    /** @return array<mixed> */
    private function wooSelectedShippingRates(): array
    {
        $rates = $this->session()->get('chosen_shipping_methods', []);
        if (! is_array($rates)) {
            throw new InvalidArgumentException('WooCommerce chosen shipping methods are unavailable.');
        }

        return $rates;
    }

    /** @param mixed $rate */
    private function shippingRateId($rate): ?string
    {
        if (is_string($rate)) {
            return '' === trim($rate) ? null : $rate;
        }
        if (is_object($rate) && method_exists($rate, 'get_id')) {
            $id = (string) $rate->get_id();

            return '' === $id ? null : $id;
        }
        if (is_array($rate) && is_string($rate['id'] ?? null) && '' !== $rate['id']) {
            return $rate['id'];
        }

        return null;
    }

    private function wooSession(): \WC_Session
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
}
