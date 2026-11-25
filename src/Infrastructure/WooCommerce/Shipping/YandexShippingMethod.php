<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Shipping;

use DateTimeImmutable;
use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Admin\Settings\DeliveryProfileCodec;
use Yandex\Delivery\WooCommerce\Admin\Settings\SettingsSchema;
use Yandex\Delivery\WooCommerce\Admin\Settings\ShippingInstanceSettingsCodec;
use Yandex\Delivery\WooCommerce\Admin\Settings\ShippingProfileInstanceDocumentCodec;
use Yandex\Delivery\WooCommerce\Checkout\Policy\EffectiveShippingSettings;
use Yandex\Delivery\WooCommerce\Domain\Policy\PaymentDecision;
use Yandex\Delivery\WooCommerce\Domain\Policy\PricingPolicy;
use Yandex\Delivery\WooCommerce\Domain\Dto\QuoteSnapshot;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\PackageIdentity;
use Yandex\Delivery\WooCommerce\Checkout\Rate\PickupRateBootstrap;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Order\Package\ShippingItemPackageMetadataWriter;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Order\Package\InternalShippingItemMeta;

/**
 * WooCommerce boundary for an already-prepared courier quote.
 *
 * This method intentionally consumes only the snapshot supplied with the
 * package. It does not select a rate, create a shipment, or otherwise alter
 * checkout state.
 *
 * @method mixed                get_option(string $key, mixed $default)
 * @method array<string, mixed> get_post_data()
 * @method string               get_field_key(string $key)
 * @method string               get_instance_option_key()
 * @method void                 add_error(string $message)
 * @method void                 add_rate(array<string, mixed> $rate)
 * @property string                              $id
 * @property string                              $title
 * @property int                                 $instance_id
 * @property array<string, mixed>                $instance_settings
 * @property array<string, array<string, mixed>> $instance_form_fields
 */
final class YandexShippingMethod extends \WC_Shipping_Method
{
    public const PACKAGE_QUOTE_SNAPSHOT        = 'yandex_delivery_quote_snapshot';
    public const PACKAGE_PICKUP_QUOTE_SNAPSHOT = 'yandex_delivery_pickup_quote_snapshot';
    public const PACKAGE_PICKUP_BOOTSTRAP       = 'yandex_delivery_pickup_bootstrap';
    public const PACKAGE_COURIER_GROUP_RATE     = 'yandex_delivery_courier_group_rate';
    public const PACKAGE_COURIER_GROUP_BOOTSTRAP = 'yandex_delivery_courier_group_bootstrap';
    public const PACKAGE_PICKUP_GROUP_RATE      = 'yandex_delivery_pickup_group_rate';
    public const PACKAGE_PICKUP_GROUP_BOOTSTRAP = 'yandex_delivery_pickup_group_bootstrap';

    public const GROUP_FINGERPRINT_META_KEY     = InternalShippingItemMeta::GROUP_FINGERPRINT;
    public const AGGREGATE_FINGERPRINT_META_KEY = InternalShippingItemMeta::AGGREGATE_FINGERPRINT;
    public const GROUP_LEG_COUNT_META_KEY       = InternalShippingItemMeta::GROUP_LEG_COUNT;
    public const GROUP_ROLE_META_KEY            = InternalShippingItemMeta::GROUP_ROLE;
    public const GROUP_MODE_META_KEY            = InternalShippingItemMeta::GROUP_MODE;
    public const COST_ALLOCATION_META_KEY       = InternalShippingItemMeta::CUSTOMER_COST_ALLOCATION;

    /** @var int */
    private $instanceId;

    /** @var string */ private $courierTitle;
    /** @var string */ private $pickupTitle;
    /** @var EffectiveShippingSettings|null */ private $effectiveSettings;

    /**
     * @param int|string $instanceId
     */
    public function __construct($instanceId = 0)
    {
        $this->instanceId         = self::normalizeInstanceId($instanceId);
        $this->id                 = RateIds::METHOD;
        $this->instance_id        = $this->instanceId;
        $this->method_title       = __('Yandex Delivery', 'yandex-delivery-for-woocommerce');
        $this->method_description = __(
            'Courier delivery and pickup points from Yandex Delivery.',
            'yandex-delivery-for-woocommerce',
        );
        $this->supports           = [ 'shipping-zones', 'instance-settings', 'instance-settings-modal' ];

        $this->init_instance_form_fields();
        $this->init_instance_settings();
        $this->title = __('Yandex Delivery', 'yandex-delivery-for-woocommerce');
        $this->effectiveSettings = $this->resolveRuntimeSettings();
        $this->courierTitle = null === $this->effectiveSettings
            ? self::instanceDefault(SettingsSchema::INSTANCE_COURIER_TITLE)
            : $this->effectiveSettings->getCourierTitle();
        $this->pickupTitle = null === $this->effectiveSettings
            ? self::instanceDefault(SettingsSchema::INSTANCE_PICKUP_TITLE)
            : $this->effectiveSettings->getPickupTitle();
    }

    /**
     * Registers the method using its stable WooCommerce method ID.
     *
     * @param array<string, string> $methods
     * @return array<string, string>
     */
    public static function register(array $methods): array
    {
        $methods[ RateIds::METHOD ] = self::class;

        return $methods;
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- WooCommerce method contract.
    public function init_instance_form_fields(): void
    {
        $this->instance_form_fields = ShippingMethodSettings::instanceFormFields();
    }

    /**
     * Validate the complete form before WooCommerce writes any individual
     * value, so dependent fields fail atomically and preserve the prior option.
     *
     * @return bool
     */
    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- WooCommerce method contract.
    public function process_admin_options()
    {
        $requestedInstanceId = self::requestedInstanceId();
        if (1 > $this->instanceId || ! self::matchesInstanceId($requestedInstanceId, $this->instanceId)) {
            $this->add_error(
                __(
                    'Open a specific Yandex Delivery shipping method before saving its settings.',
                    'yandex-delivery-for-woocommerce',
                ),
            );

            return false;
        }

        try {
            $profile = $this->submittedDeliveryProfile();
            $document = $this->submittedInstanceDocument($profile);
        } catch (InvalidArgumentException $exception) {
            $this->add_error(
                __('Check the highlighted shipping method settings and try again.', 'yandex-delivery-for-woocommerce'),
            );

            return false;
        }

        $optionKey = $this->get_instance_option_key();
        $updated = update_option($optionKey, $document, true);
        if (false === $updated && get_option($optionKey, null) !== $document) {
            $this->add_error(
                __(
                    'Yandex Delivery shipping method settings could not be saved. Try again.',
                    'yandex-delivery-for-woocommerce',
                ),
            );

            return false;
        }

        $this->instance_settings = $document;

        return $updated;
    }

    /**
     * @param string $key
     * @param mixed  $value
     * @return mixed
     */
    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- WooCommerce field validator contract.
    public function validate_text_field($key, $value)
    {
        return SettingsSchema::normalizeShippingInstanceFormValue((string) $key, $value);
    }

    /**
     * @param string $key
     * @param mixed  $value
     * @return mixed
     */
    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- WooCommerce field validator contract.
    public function validate_checkbox_field($key, $value)
    {
        return SettingsSchema::normalizeShippingInstanceFormValue(
            (string) $key,
            null === $value ? 'no' : $value,
        );
    }

    /**
     * @param string $key
     * @param mixed  $value
     * @return mixed
     */
    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- WooCommerce field validator contract.
    public function validate_select_field($key, $value)
    {
        return SettingsSchema::normalizeShippingInstanceFormValue((string) $key, $value);
    }

    /**
     * @param string $key
     * @param mixed  $value
     * @return mixed
     */
    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- WooCommerce custom field validator contract.
    public function validate_ydwc_decimal_minor_units_field($key, $value)
    {
        return SettingsSchema::normalizeShippingInstanceFormValue((string) $key, $value);
    }

    /**
     * @param string $key
     * @param mixed  $value
     * @return mixed
     */
    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- WooCommerce custom field validator contract.
    public function validate_ydwc_decimal_basis_points_field($key, $value)
    {
        return SettingsSchema::normalizeShippingInstanceFormValue((string) $key, $value);
    }

    /**
     * @param string $key
     * @param mixed  $value
     * @return mixed
     */
    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- WooCommerce custom field validator contract.
    public function validate_ydwc_non_negative_integer_field($key, $value)
    {
        return SettingsSchema::normalizeShippingInstanceFormValue((string) $key, $value);
    }

    /**
     * @param string               $key
     * @param array<string, mixed> $data
     */
    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- WooCommerce custom field renderer contract.
    public function generate_ydwc_decimal_minor_units_html($key, $data): string
    {
        return $this->generateCanonicalNumberField((string) $key, $data, 'text', 'decimal');
    }

    /**
     * @param string               $key
     * @param array<string, mixed> $data
     */
    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- WooCommerce custom field renderer contract.
    public function generate_ydwc_decimal_basis_points_html($key, $data): string
    {
        return $this->generateCanonicalNumberField((string) $key, $data, 'text', 'decimal');
    }

    /**
     * @param string               $key
     * @param array<string, mixed> $data
     */
    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- WooCommerce custom field renderer contract.
    public function generate_ydwc_non_negative_integer_html($key, $data): string
    {
        return $this->generateCanonicalNumberField((string) $key, $data, 'number', 'numeric');
    }

    /**
     * Render the complete ownership editor as one WooCommerce instance field.
     * CSS uses the ownership checkbox as the sole disclosure controller.
     *
     * @param string               $key
     * @param array<string, mixed> $data
     */
    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- WooCommerce custom field renderer contract.
    public function generate_ydwc_delivery_profile_html($key, $data): string
    {
        $global = $this->globalDeliveryProfile();
        $document = $this->storedInstanceDocument();
        $override = is_array($document['profile_override']) ? $document['profile_override'] : $global;
        $isOverride = ShippingProfileInstanceDocumentCodec::MODE_OVERRIDE === $document['profile_mode'];
        $effective = $isOverride ? $override : $global;
        $toggleId = $this->get_field_key('profile_override_enabled');
        $versionName = $this->get_field_key('profile_contract_version');
        $link = function_exists('admin_url')
            ? admin_url('admin.php?page=yandex-delivery-profile#ydwc-settings-delivery-defaults')
            : 'admin.php?page=yandex-delivery-profile#ydwc-settings-delivery-defaults';

        $html = '<tr class="ydwc-profile-editor-row"><th scope="row" class="titledesc">'
            . self::escapeHtml((string) ($data['title'] ?? __('Delivery profile', 'yandex-delivery-for-woocommerce')))
            . '</th><td class="forminp"><div class="ydwc-profile-editor">';
        $html .= '<input type="hidden" name="' . self::escapeAttribute($versionName) . '" value="'
            . ShippingProfileInstanceDocumentCodec::CONTRACT_VERSION . '" />';
        $html .= '<input type="checkbox" class="ydwc-profile-editor__toggle" name="'
            . self::escapeAttribute($toggleId) . '" id="' . self::escapeAttribute($toggleId)
            . '" value="1" aria-controls="ydwc-profile-override-' . $this->instanceId . '"'
            . ($isOverride ? ' checked="checked"' : '') . ' />';
        $html .= '<div class="ydwc-profile-editor__mode"><label for="' . self::escapeAttribute($toggleId) . '"><strong>'
            . self::escapeHtml(__('Individual settings for this zone', 'yandex-delivery-for-woocommerce'))
            . '</strong></label><p class="description">'
            . self::escapeHtml(
                __(
                    'When off, the global delivery profile is the only active source.',
                    'yandex-delivery-for-woocommerce',
                ),
            )
            . '</p></div>';
        $html .= $this->effectiveProfileSummary($effective, $isOverride, $link);
        $html .= '<div class="ydwc-profile-editor__override" id="ydwc-profile-override-' . $this->instanceId . '">';
        $html .= '<p class="description">'
            . self::escapeHtml(
                __(
                    'This complete profile replaces the global profile for this zone. No values are mixed.',
                    'yandex-delivery-for-woocommerce',
                ),
            )
            . '</p>';
        $html .= $this->profileFields($override);
        $html .= '</div></div></td></tr>';

        return $html;
    }

    /**
     * Adds the courier rate only when a current prepared quote belongs to this
     * package. The package itself is treated as read-only input.
     *
     * @param array<string, mixed> $package
     */
    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- WooCommerce method contract.
    public function calculate_shipping($package = []): void
    {
        if (! is_array($package) || null === $this->effectiveSettings) {
            return;
        }
        if (function_exists('apply_filters')) {
            $prepared = apply_filters('yandex_delivery_checkout_prepare_package', $package, $this->instanceId);
            if (! is_array($prepared)) {
                return;
            }
            $package = $prepared;
        }

        $courierGroup = $package[ self::PACKAGE_COURIER_GROUP_RATE ] ?? null;
        $snapshot     = $this->preparedSnapshot($package);
        if (
            $this->instanceFeatureEnabled(SettingsSchema::INSTANCE_COURIER_ENABLED)
            && $courierGroup instanceof GroupRatePresentation
        ) {
            $this->addGroupRate($courierGroup, RateIds::courierRateId($this->instanceId), $this->courierTitle);
        } elseif (
            $this->instanceFeatureEnabled(SettingsSchema::INSTANCE_COURIER_ENABLED)
            && null !== $snapshot
        ) {
            $this->addSnapshotRate($snapshot, RateIds::courierRateId($this->instanceId), $this->courierTitle);
        } elseif ($this->instanceFeatureEnabled(SettingsSchema::INSTANCE_COURIER_ENABLED)) {
            $courierBootstrap = $package[ self::PACKAGE_COURIER_GROUP_BOOTSTRAP ] ?? null;
            if ($courierBootstrap instanceof GroupCourierBootstrap) {
                $this->addGroupCourierBootstrapRate($courierBootstrap);
            }
        }

        $pickupGroup = $package[ self::PACKAGE_PICKUP_GROUP_RATE ] ?? null;
        $pickup      = $package[ self::PACKAGE_PICKUP_QUOTE_SNAPSHOT ] ?? null;
        if (
            $this->instanceFeatureEnabled(SettingsSchema::INSTANCE_PICKUP_ENABLED)
            && $pickupGroup instanceof GroupRatePresentation
        ) {
            $this->addGroupRate(
                $pickupGroup,
                RateIds::pickupRateId($this->instanceId),
                $this->pickupTitle,
            );
        } elseif (
            $this->instanceFeatureEnabled(SettingsSchema::INSTANCE_PICKUP_ENABLED)
            && $pickup instanceof QuoteSnapshot
            && ! $pickup->isExpiredAt(new DateTimeImmutable('now'))
        ) {
            $this->addSnapshotRate(
                $pickup,
                RateIds::pickupRateId($this->instanceId),
                $this->pickupTitle,
            );
        } elseif ($this->instanceFeatureEnabled(SettingsSchema::INSTANCE_PICKUP_ENABLED)) {
            $groupBootstrap = $package[ self::PACKAGE_PICKUP_GROUP_BOOTSTRAP ] ?? null;
            if ($groupBootstrap instanceof GroupPickupBootstrap) {
                $this->addGroupPickupBootstrapRate($groupBootstrap, ! empty($package['_ydwc_checkout_city_price']));

                return;
            }
            $bootstrap = $package[ self::PACKAGE_PICKUP_BOOTSTRAP ] ?? null;
            if ($bootstrap instanceof PickupRateBootstrap) {
                $this->addPickupBootstrapRate($bootstrap);
            }
        }
    }

    private function addGroupCourierBootstrapRate(GroupCourierBootstrap $bootstrap): void
    {
        $identity = $bootstrap->getIdentity();
        $scope    = $identity->getScope();
        $rateId   = RateIds::courierRateId($this->instanceId);
        if (
            ! hash_equals($rateId, $identity->getSelectedRateId())
            || ! hash_equals((string) $this->instanceId, $scope->getShippingMethodInstanceId())
        ) {
            return;
        }

        $owner = $bootstrap->isCanonicalOwner();
        $label = $owner
            ? sprintf(
                /* translators: %s: configured shipping method title. */
                __('%s — enter the delivery address to calculate the price', 'yandex-delivery-for-woocommerce'),
                $this->courierTitle,
            )
            : $this->courierTitle;
        $metadata = array_merge(
            $this->packageMetadata($identity, $bootstrap->getPackageFingerprint()),
            [
                self::GROUP_FINGERPRINT_META_KEY => $bootstrap->getGroupFingerprint(),
                self::GROUP_LEG_COUNT_META_KEY   => $bootstrap->getLegCount(),
                self::GROUP_ROLE_META_KEY        => $owner
                    ? GroupRatePresentation::ROLE_OWNER
                    : GroupRatePresentation::ROLE_COMPANION,
                self::GROUP_MODE_META_KEY        => 'courier',
                self::COST_ALLOCATION_META_KEY   => $owner ? 'aggregate' : 'zero',
                '_ydwc_courier_address_required' => $owner ? 'yes' : 'no',
            ],
        );

        $this->add_rate(
            [
                'id'        => $rateId,
                'label'     => $label,
                'cost'      => '0.00',
                'taxes'     => false,
                'meta_data' => $metadata,
            ],
        );
    }

    private function addGroupPickupBootstrapRate(GroupPickupBootstrap $bootstrap, bool $cityPrice): void
    {
        $identity = $bootstrap->getIdentity();
        $scope    = $identity->getScope();
        $rateId   = RateIds::pickupRateId($this->instanceId);
        if (
            ! hash_equals($rateId, $identity->getSelectedRateId())
            || ! hash_equals((string) $this->instanceId, $scope->getShippingMethodInstanceId())
        ) {
            return;
        }

        $owner = $bootstrap->isCanonicalOwner();
        $estimate = $bootstrap->getEstimateMinorUnits();
        $label = $owner && null === $estimate
            ? sprintf(
                /* translators: %s: configured shipping method title. */
                __('%s — choose a pickup point to calculate the price', 'yandex-delivery-for-woocommerce'),
                $this->pickupTitle,
            )
            : $this->pickupTitle;
        if ($owner && ! $cityPrice && null !== $estimate) {
            $label = sprintf(
                /* translators: %s: configured shipping method title. */
                __('%s — estimated price, choose a pickup point', 'yandex-delivery-for-woocommerce'),
                $this->pickupTitle,
            );
        }
        $metadata = array_merge(
            $this->packageMetadata($identity, $bootstrap->getPackageFingerprint()),
            [
                self::GROUP_FINGERPRINT_META_KEY => $bootstrap->getGroupFingerprint(),
                self::GROUP_LEG_COUNT_META_KEY   => $bootstrap->getLegCount(),
                self::GROUP_ROLE_META_KEY        => $owner
                    ? GroupRatePresentation::ROLE_OWNER
                    : GroupRatePresentation::ROLE_COMPANION,
                self::GROUP_MODE_META_KEY        => 'pickup',
                self::COST_ALLOCATION_META_KEY   => $owner ? 'aggregate' : 'zero',
                '_ydwc_pickup_selection_required' => $owner ? 'yes' : 'no',
                '_ydwc_pickup_estimate_available' => null !== $estimate ? 'yes' : 'no',
            ],
        );

        $this->add_rate(
            [
                'id'        => $rateId,
                'label'     => $label,
                'cost'      => self::decimalCost($owner ? ($estimate ?? 0) : 0),
                'taxes'     => false,
                'meta_data' => $metadata,
            ],
        );
    }

    private function addGroupRate(GroupRatePresentation $presentation, string $rateId, string $label): void
    {
        $quote    = $presentation->getLegQuote();
        $identity = $quote->getPackageIdentity();
        $scope    = $identity->getScope();
        if (
            $quote->isExpiredAt(new DateTimeImmutable('now'))
            || ! hash_equals($rateId, $identity->getSelectedRateId())
            || ! hash_equals((string) $this->instanceId, $scope->getShippingMethodInstanceId())
        ) {
            return;
        }

        if ($presentation->isCanonicalOwner()) {
            $days = $presentation->getEstimatedDeliveryDays();
            $estimate = is_int($days)
                ? sprintf(
                    /* translators: %d: estimated number of delivery days. */
                    _n('%d day', '%d days', $days, 'yandex-delivery-for-woocommerce'),
                    $days,
                )
                : __('Delivery time to be confirmed', 'yandex-delivery-for-woocommerce');
            $label = sprintf(
                /* translators: 1: shipping rate label, 2: localized delivery estimate. */
                __('%1$s — %2$s', 'yandex-delivery-for-woocommerce'),
                $label,
                $estimate,
            );
        }

        $this->add_rate(
            [
                'id'        => $rateId,
                'label'     => $label,
                'cost'      => self::decimalCost($presentation->getCustomerCostMinorUnits()),
                'taxes'     => false,
                'meta_data' => array_merge(
                    $this->packageMetadata($identity, $quote->getFingerprint()),
                    [
                        self::GROUP_FINGERPRINT_META_KEY     => $presentation->getGroupFingerprint(),
                        self::AGGREGATE_FINGERPRINT_META_KEY => $presentation->getAggregateFingerprint(),
                        self::GROUP_LEG_COUNT_META_KEY       => $presentation->getLegCount(),
                        self::GROUP_ROLE_META_KEY            => $presentation->getRole(),
                        self::GROUP_MODE_META_KEY            => $presentation->getMode(),
                        self::COST_ALLOCATION_META_KEY       => $presentation->isCanonicalOwner()
                            ? 'aggregate'
                            : 'zero',
                    ],
                ),
            ],
        );
    }

    private function addPickupBootstrapRate(PickupRateBootstrap $bootstrap): void
    {
        $identity = $bootstrap->getIdentity();
        $scope    = $identity->getScope();
        $rateId   = RateIds::pickupRateId($this->instanceId);
        if (
            ! hash_equals($rateId, $identity->getSelectedRateId())
            || ! hash_equals((string) $this->instanceId, $scope->getShippingMethodInstanceId())
        ) {
            return;
        }

        $this->add_rate(
            [
                'id'        => $rateId,
                'label'     => sprintf(
                    /* translators: %s: configured shipping method title. */
                    __('%s — choose a pickup point to calculate the price', 'yandex-delivery-for-woocommerce'),
                    $this->pickupTitle,
                ),
                'cost'      => '0.00',
                'taxes'     => false,
                'meta_data' => [
                    ShippingItemPackageMetadataWriter::PACKAGE_KEY_META_KEY =>
                        $scope->getPackageKey(),
                    ShippingItemPackageMetadataWriter::SHIPPING_METHOD_INSTANCE_ID_META_KEY =>
                        $scope->getShippingMethodInstanceId(),
                    ShippingItemPackageMetadataWriter::SELECTED_RATE_ID_META_KEY =>
                        $identity->getSelectedRateId(),
                    ShippingItemPackageMetadataWriter::FINGERPRINT_META_KEY =>
                        $bootstrap->getPackageFingerprint(),
                    '_ydwc_pickup_selection_required' => 'yes',
                ],
            ],
        );
    }

    private function addSnapshotRate(QuoteSnapshot $snapshot, string $rateId, string $label): void
    {
        $identity = $snapshot->getPackageIdentity();
        $scope    = $identity->getScope();
        if (
            ! hash_equals($rateId, $identity->getSelectedRateId())
            || ! hash_equals((string) $this->instanceId, $scope->getShippingMethodInstanceId())
        ) {
            return;
        }
        $days = $snapshot->getEstimatedDeliveryDays();
        if (is_int($days)) {
            $deliveryEstimate = sprintf(
                /* translators: %d: estimated number of delivery days. */
                _n('%d day', '%d days', $days, 'yandex-delivery-for-woocommerce'),
                $days,
            );
            $label = sprintf(
                /* translators: 1: shipping rate label, 2: localized delivery estimate. */
                __('%1$s — %2$s', 'yandex-delivery-for-woocommerce'),
                $label,
                $deliveryEstimate,
            );
        }

        $this->add_rate(
            [
                'id'        => $rateId,
                'label'     => $label,
                'cost'      => self::decimalCost($snapshot->getAdjustedPrice()->getMinorUnits()),
                'taxes'     => false,
                'meta_data' => $this->packageMetadata($identity, $snapshot->getFingerprint()),
            ],
        );
    }

    /**
     * @param PackageIdentity $identity PackageIdentity-compatible immutable quote identity.
     * @return array<string, string>
     */
    private function packageMetadata($identity, string $fingerprint): array
    {
        $scope = $identity->getScope();

        return [
            ShippingItemPackageMetadataWriter::PACKAGE_KEY_META_KEY => $scope->getPackageKey(),
            ShippingItemPackageMetadataWriter::SHIPPING_METHOD_INSTANCE_ID_META_KEY =>
                $scope->getShippingMethodInstanceId(),
            ShippingItemPackageMetadataWriter::SELECTED_RATE_ID_META_KEY =>
                $identity->getSelectedRateId(),
            ShippingItemPackageMetadataWriter::FINGERPRINT_META_KEY => $fingerprint,
        ];
    }

    /**
     * @param array<string, mixed> $package
     */
    private function preparedSnapshot(array $package): ?QuoteSnapshot
    {
        if (! array_key_exists(self::PACKAGE_QUOTE_SNAPSHOT, $package)) {
            return null;
        }

        $snapshot = $package[ self::PACKAGE_QUOTE_SNAPSHOT ];
        if (! $snapshot instanceof QuoteSnapshot) {
            return null;
        }

        if ($snapshot->isExpiredAt(new DateTimeImmutable('now'))) {
            return null;
        }

        return $snapshot;
    }

    /** @param mixed $instanceId */
    private static function normalizeInstanceId($instanceId): int
    {
        if (is_int($instanceId) && 0 <= $instanceId) {
            return $instanceId;
        }
        if (is_string($instanceId) && ctype_digit($instanceId)) {
            return (int) $instanceId;
        }

        throw new InvalidArgumentException('Shipping method instance ID must be a non-negative integer.');
    }

    private function instanceFeatureEnabled(string $key): bool
    {
        if (null === $this->effectiveSettings) {
            return false;
        }
        $settings = $this->effectiveSettings->getCheckoutSettings();

        if (SettingsSchema::INSTANCE_COURIER_ENABLED === $key) {
            return $settings->isCourierEnabled();
        }
        if (SettingsSchema::INSTANCE_PICKUP_ENABLED === $key) {
            return $settings->isPickupEnabled();
        }

        return false;
    }

    private function resolveRuntimeSettings(): ?EffectiveShippingSettings
    {
        if (1 > $this->instanceId) {
            return null;
        }

        try {
            return (new CheckoutInstanceSettingsReader())->readEffective((string) $this->instanceId);
        } catch (InvalidArgumentException $exception) {
            return null;
        }
    }

    private static function instanceDefault(string $key): string
    {
        $definition = SettingsSchema::shippingInstanceDefinition();

        return isset($definition[ $key ]['default']) ? (string) $definition[ $key ]['default'] : 'no';
    }

    private static function decimalCost(int $minorUnits): string
    {
        return intdiv($minorUnits, 100) . '.' . str_pad((string) ($minorUnits % 100), 2, '0', STR_PAD_LEFT);
    }

    /** @param mixed $value */
    private static function matchesInstanceId($value, int $instanceId): bool
    {
        if (is_int($value)) {
            return $value === $instanceId;
        }

        return is_string($value) && ctype_digit($value) && (int) $value === $instanceId;
    }

    private static function requestedInstanceId(): ?string
    {
        // WooCommerce's zone AJAX boundary owns nonce/capability checks; this
        // read preserves its separate instance-intent boundary.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WooCommerce verifies nonce/capability.
        return isset($_REQUEST['instance_id']) && is_scalar($_REQUEST['instance_id'])
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WooCommerce verifies nonce/capability.
            ? sanitize_text_field((string) wp_unslash($_REQUEST['instance_id']))
            : null;
    }

    /**
     * @param array<string, mixed> $profile
     * @return array<string, mixed>
     */
    private function submittedInstanceDocument(array $profile): array
    {
        $postData = $this->get_post_data();
        $override = $this->submittedCheckbox($postData, $this->get_field_key('profile_override_enabled'));
        if ($override) {
            return ShippingProfileInstanceDocumentCodec::overriding($profile);
        }

        $dormant = null;
        $stored = $this->rawStoredInstanceSettings();
        try {
            $previous = ShippingProfileInstanceDocumentCodec::normalize($stored);
            if (is_array($previous['profile_override'])) {
                $dormant = $previous['profile_override'];
            }
        } catch (InvalidArgumentException $exception) {
            // A malformed legacy/dormant value is never active and may be
            // replaced only by the complete profile explicitly posted here.
        }

        return ShippingProfileInstanceDocumentCodec::inheriting($dormant ?? $profile);
    }

    /** @return array<string,mixed> */
    private function submittedDeliveryProfile(): array
    {
        $postData = $this->get_post_data();
        if (! is_array($postData)) {
            throw new InvalidArgumentException('Shipping-method instance form data must be a map.');
        }
        $versionKey = $this->get_field_key('profile_contract_version');
        if (
            ! array_key_exists($versionKey, $postData)
            || (string) ShippingProfileInstanceDocumentCodec::CONTRACT_VERSION !== $postData[ $versionKey ]
        ) {
            throw new InvalidArgumentException('Shipping profile instance form contract is incomplete.');
        }

        $expected = [
            $versionKey => true,
            $this->get_field_key('profile_override_enabled') => true,
        ];
        $shipping = [ SettingsSchema::INSTANCE_TITLE => 'Yandex Delivery' ];
        foreach (SettingsSchema::shippingInstanceDefinition() as $key => $field) {
            if (SettingsSchema::INSTANCE_TITLE === $key) {
                continue;
            }
            $fieldKey = $this->profileFieldKey('shipping', $key);
            $expected[ $fieldKey ] = true;
            if ('yes_no' === $field['type']) {
                $shipping[ $key ] = array_key_exists($fieldKey, $postData) ? $postData[ $fieldKey ] : 'no';
                continue;
            }
            if (! array_key_exists($fieldKey, $postData) || ! is_scalar($postData[ $fieldKey ])) {
                throw new InvalidArgumentException('The complete delivery profile form is required.');
            }
            $shipping[ $key ] = $postData[ $fieldKey ];
        }

        foreach (array_keys($postData) as $postedKey) {
            if (
                is_string($postedKey)
                && 0 === strpos($postedKey, $this->get_field_key('profile_'))
                && ! isset($expected[ $postedKey ])
                && ! in_array(
                    $postedKey,
                    array_merge(
                        $this->expectedFallbackFieldKeys(),
                        $this->expectedServiceFieldKeys(),
                    ),
                    true,
                )
            ) {
                throw new InvalidArgumentException('Unknown shipping profile form field.');
            }
        }

        $shipping = ShippingInstanceSettingsCodec::normalizeForm($shipping);
        if (function_exists('apply_filters')) {
            $shipping = apply_filters(
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Preserve the standard WooCommerce shipping-instance extension hook.
                'woocommerce_shipping_' . $this->id . '_instance_settings_values',
                $shipping,
                $this,
            );
        }
        if (! is_array($shipping)) {
            throw new InvalidArgumentException('Filtered shipping-method instance settings must be a map.');
        }
        $shipping = ShippingInstanceSettingsCodec::normalize($shipping);
        unset($shipping[ SettingsSchema::INSTANCE_TITLE ]);

        $fallback = [];
        foreach ([ 'weight', 'length', 'width', 'height', 'weight_unit', 'dimension_unit' ] as $key) {
            $fieldKey = $this->profileFieldKey('fallback', $key);
            if (! array_key_exists($fieldKey, $postData) || ! is_scalar($postData[ $fieldKey ])) {
                throw new InvalidArgumentException('The complete product fallback form is required.');
            }
            $fallback[ $key ] = (string) $postData[ $fieldKey ];
        }
        $fallback = [
            'enabled' => $this->submittedCheckbox(
                $postData,
                $this->profileFieldKey('fallback', 'enabled'),
            ),
        ] + $fallback;

        return DeliveryProfileCodec::normalize([
            'schema_version' => DeliveryProfileCodec::SCHEMA_VERSION,
            'shipping' => $shipping,
            'product_physical_fallback' => $fallback,
            'item_services' => [
                'fitting' => $this->submittedCheckbox(
                    $postData,
                    $this->profileFieldKey('service', 'fitting'),
                ),
                'particular_items_refuse' => $this->submittedCheckbox(
                    $postData,
                    $this->profileFieldKey('service', 'particular_items_refuse'),
                ),
            ],
        ]);
    }

    /** @param array<string,mixed> $postData */
    private function submittedCheckbox(array $postData, string $key): bool
    {
        if (! array_key_exists($key, $postData)) {
            return false;
        }
        if ('1' !== $postData[ $key ] && 1 !== $postData[ $key ]) {
            throw new InvalidArgumentException('Shipping profile checkbox value is invalid.');
        }

        return true;
    }

    /** @return string[] */
    private function expectedFallbackFieldKeys(): array
    {
        return array_map(
            function (string $key): string {
                return $this->profileFieldKey('fallback', $key);
            },
            [ 'enabled', 'weight', 'length', 'width', 'height', 'weight_unit', 'dimension_unit' ],
        );
    }

    /** @return string[] */
    private function expectedServiceFieldKeys(): array
    {
        return [
            $this->profileFieldKey('service', 'fitting'),
            $this->profileFieldKey('service', 'particular_items_refuse'),
        ];
    }

    private function profileFieldKey(string $section, string $key): string
    {
        return $this->get_field_key('profile_' . $section . '_' . $key);
    }

    /** @return array<string,mixed> */
    private function storedInstanceDocument(): array
    {
        try {
            return ShippingProfileInstanceDocumentCodec::normalize($this->rawStoredInstanceSettings());
        } catch (InvalidArgumentException $exception) {
            return ShippingProfileInstanceDocumentCodec::inheriting();
        }
    }

    /** @return array<string,mixed> */
    private function rawStoredInstanceSettings(): array
    {
        $stored = function_exists('get_option') ? get_option($this->get_instance_option_key(), []) : [];

        return is_array($stored) ? $stored : [];
    }

    /** @return array<string,mixed> */
    private function globalDeliveryProfile(): array
    {
        $settings = function_exists('get_option') ? get_option(SettingsSchema::OPTION_NAME, []) : [];
        $profile = is_array($settings)
            && isset($settings['delivery_profile'])
            && is_array($settings['delivery_profile'])
            ? $settings['delivery_profile']
            : DeliveryProfileCodec::defaults();
        try {
            return DeliveryProfileCodec::normalize($profile);
        } catch (InvalidArgumentException $exception) {
            return DeliveryProfileCodec::defaults();
        }
    }

    // phpcs:disable Generic.Files.LineLength.TooLong -- Declarative field definitions remain readable as one field per line.
    /** @param array<string,mixed> $profile */
    private function effectiveProfileSummary(array $profile, bool $override, string $link): string
    {
        $shipping = $profile['shipping'];
        $courier = 'yes' === $shipping[ SettingsSchema::INSTANCE_COURIER_ENABLED ]
            /* translators: %s: delivery method name. */
            ? sprintf(__('Enabled: %s', 'yandex-delivery-for-woocommerce'), $shipping[ SettingsSchema::INSTANCE_COURIER_TITLE ])
            : __('Disabled', 'yandex-delivery-for-woocommerce');
        $pickup = 'yes' === $shipping[ SettingsSchema::INSTANCE_PICKUP_ENABLED ]
            /* translators: %s: delivery method name. */
            ? sprintf(__('Enabled: %s', 'yandex-delivery-for-woocommerce'), $shipping[ SettingsSchema::INSTANCE_PICKUP_TITLE ])
            : __('Disabled', 'yandex-delivery-for-woocommerce');
        $price = sprintf(
            /* translators: 1: fixed markup in RUB, 2: percentage markup. */
            __('Fixed %1$s RUB; markup %2$s%%', 'yandex-delivery-for-woocommerce'),
            SettingsSchema::shippingInstanceDisplayValue(
                SettingsSchema::INSTANCE_FIXED_MARKUP_MINOR_UNITS,
                $shipping[ SettingsSchema::INSTANCE_FIXED_MARKUP_MINOR_UNITS ],
            ),
            SettingsSchema::shippingInstanceDisplayValue(
                SettingsSchema::INSTANCE_PERCENTAGE_MARKUP_BASIS_POINTS,
                $shipping[ SettingsSchema::INSTANCE_PERCENTAGE_MARKUP_BASIS_POINTS ],
            ),
        );

        return '<section class="ydwc-profile-editor__summary" aria-label="'
            . self::escapeAttribute(__('Effective delivery settings', 'yandex-delivery-for-woocommerce')) . '"><p><strong>'
            . self::escapeHtml(
                $override
                    ? __('Effective owner: this zone', 'yandex-delivery-for-woocommerce')
                    : __('Effective owner: global delivery profile', 'yandex-delivery-for-woocommerce'),
            )
            . '</strong></p><dl><div><dt>' . self::escapeHtml(__('Courier', 'yandex-delivery-for-woocommerce'))
            . '</dt><dd>' . self::escapeHtml($courier) . '</dd></div><div><dt>'
            . self::escapeHtml(__('Pickup', 'yandex-delivery-for-woocommerce')) . '</dt><dd>'
            . self::escapeHtml($pickup) . '</dd></div><div><dt>'
            . self::escapeHtml(__('Price policy', 'yandex-delivery-for-woocommerce')) . '</dt><dd>'
            . self::escapeHtml($price) . '</dd></div></dl><p><a href="' . self::escapeAttribute($link) . '">'
            . self::escapeHtml(__('Open global delivery profile', 'yandex-delivery-for-woocommerce'))
            . '</a></p></section>';
    }

    /** @param array<string,mixed> $profile */
    private function profileFields(array $profile): string
    {
        $shipping = $profile['shipping'];
        $fallback = $profile['product_physical_fallback'];
        $services = $profile['item_services'];

        $html = $this->profileFieldset(__('Delivery types', 'yandex-delivery-for-woocommerce'), [
            $this->textProfileField('shipping', SettingsSchema::INSTANCE_COURIER_TITLE, __('Courier customer name', 'yandex-delivery-for-woocommerce'), $shipping[ SettingsSchema::INSTANCE_COURIER_TITLE ]),
            $this->checkboxProfileField('shipping', SettingsSchema::INSTANCE_COURIER_ENABLED, __('Enable courier delivery', 'yandex-delivery-for-woocommerce'), 'yes' === $shipping[ SettingsSchema::INSTANCE_COURIER_ENABLED ]),
            $this->textProfileField('shipping', SettingsSchema::INSTANCE_PICKUP_TITLE, __('Pickup customer name', 'yandex-delivery-for-woocommerce'), $shipping[ SettingsSchema::INSTANCE_PICKUP_TITLE ]),
            $this->checkboxProfileField('shipping', SettingsSchema::INSTANCE_PICKUP_ENABLED, __('Enable pickup delivery', 'yandex-delivery-for-woocommerce'), 'yes' === $shipping[ SettingsSchema::INSTANCE_PICKUP_ENABLED ]),
            $this->checkboxProfileField('shipping', SettingsSchema::INSTANCE_COMBINE_ORDER_ITEMS, __('Combine order items into one shipping place', 'yandex-delivery-for-woocommerce'), 'yes' === $shipping[ SettingsSchema::INSTANCE_COMBINE_ORDER_ITEMS ]),
        ]);
        $html .= $this->profileFieldset(__('Pickup capabilities', 'yandex-delivery-for-woocommerce'), [
            $this->checkboxProfileField('shipping', SettingsSchema::INSTANCE_MAP_ENABLED, __('Show the pickup-point map', 'yandex-delivery-for-woocommerce'), 'yes' === $shipping[ SettingsSchema::INSTANCE_MAP_ENABLED ]),
            $this->checkboxProfileField('shipping', SettingsSchema::INSTANCE_PICKUP_FILTERS_ENABLED, __('Show pickup-point filters', 'yandex-delivery-for-woocommerce'), 'yes' === $shipping[ SettingsSchema::INSTANCE_PICKUP_FILTERS_ENABLED ]),
            $this->checkboxProfileField('service', 'fitting', __('Require fitting capability', 'yandex-delivery-for-woocommerce'), $services['fitting']),
            $this->checkboxProfileField('service', 'particular_items_refuse', __('Require partial refusal capability', 'yandex-delivery-for-woocommerce'), $services['particular_items_refuse']),
        ]);
        $html .= $this->profileFieldset(__('Pricing and payment', 'yandex-delivery-for-woocommerce'), [
            $this->checkboxProfileField('shipping', SettingsSchema::INSTANCE_POSTPAY_ENABLED, __('Allow card payment on receipt', 'yandex-delivery-for-woocommerce'), 'yes' === $shipping[ SettingsSchema::INSTANCE_POSTPAY_ENABLED ]),
            $this->selectProfileField('shipping', SettingsSchema::INSTANCE_DEFAULT_PAYMENT_METHOD, __('Default payment method', 'yandex-delivery-for-woocommerce'), $shipping[ SettingsSchema::INSTANCE_DEFAULT_PAYMENT_METHOD ], [ PaymentDecision::PREPAID => __('Prepaid', 'yandex-delivery-for-woocommerce'), PaymentDecision::CARD_ON_RECEIPT => __('Card on receipt', 'yandex-delivery-for-woocommerce') ]),
            $this->checkboxProfileField('shipping', SettingsSchema::INSTANCE_FREE_SHIPPING_ENABLED, __('Enable free shipping threshold', 'yandex-delivery-for-woocommerce'), 'yes' === $shipping[ SettingsSchema::INSTANCE_FREE_SHIPPING_ENABLED ]),
            $this->numberProfileField(SettingsSchema::INSTANCE_FREE_SHIPPING_THRESHOLD_MINOR_UNITS, __('Free shipping threshold, RUB', 'yandex-delivery-for-woocommerce'), $shipping),
            $this->numberProfileField(SettingsSchema::INSTANCE_FIXED_MARKUP_MINOR_UNITS, __('Fixed markup, RUB', 'yandex-delivery-for-woocommerce'), $shipping),
            $this->numberProfileField(SettingsSchema::INSTANCE_PERCENTAGE_MARKUP_BASIS_POINTS, __('Percentage markup, %', 'yandex-delivery-for-woocommerce'), $shipping),
            $this->selectProfileField('shipping', SettingsSchema::INSTANCE_ROUNDING_STEP_MINOR_UNITS, __('Rounding step', 'yandex-delivery-for-woocommerce'), (string) $shipping[ SettingsSchema::INSTANCE_ROUNDING_STEP_MINOR_UNITS ], [ '0' => __('Disabled', 'yandex-delivery-for-woocommerce'), '100' => '1 RUB', '500' => '5 RUB', '1000' => '10 RUB', '5000' => '50 RUB', '10000' => '100 RUB' ]),
            $this->selectProfileField('shipping', SettingsSchema::INSTANCE_ROUNDING_MODE, __('Rounding mode', 'yandex-delivery-for-woocommerce'), $shipping[ SettingsSchema::INSTANCE_ROUNDING_MODE ], [ PricingPolicy::ROUND_UP => __('Up', 'yandex-delivery-for-woocommerce'), PricingPolicy::ROUND_DOWN => __('Down', 'yandex-delivery-for-woocommerce'), PricingPolicy::ROUND_NEAREST => __('Nearest', 'yandex-delivery-for-woocommerce') ]),
            $this->numberProfileField(SettingsSchema::INSTANCE_MINIMUM_PRICE_MINOR_UNITS, __('Minimum delivery price, RUB', 'yandex-delivery-for-woocommerce'), $shipping),
            $this->numberProfileField(SettingsSchema::INSTANCE_MAXIMUM_PRICE_MINOR_UNITS, __('Maximum delivery price, RUB', 'yandex-delivery-for-woocommerce'), $shipping),
            $this->textProfileField('shipping', SettingsSchema::INSTANCE_DELIVERY_DAYS_OFFSET, __('Delivery days offset', 'yandex-delivery-for-woocommerce'), (string) $shipping[ SettingsSchema::INSTANCE_DELIVERY_DAYS_OFFSET ], 'number'),
        ]);
        $html .= $this->profileFieldset(__('Product fallback dimensions', 'yandex-delivery-for-woocommerce'), [
            $this->checkboxProfileField('fallback', 'enabled', __('Use fallback for missing product values', 'yandex-delivery-for-woocommerce'), $fallback['enabled']),
            $this->textProfileField('fallback', 'weight', __('Weight', 'yandex-delivery-for-woocommerce'), $fallback['weight'], 'decimal'),
            $this->textProfileField('fallback', 'length', __('Length', 'yandex-delivery-for-woocommerce'), $fallback['length'], 'decimal'),
            $this->textProfileField('fallback', 'width', __('Width', 'yandex-delivery-for-woocommerce'), $fallback['width'], 'decimal'),
            $this->textProfileField('fallback', 'height', __('Height', 'yandex-delivery-for-woocommerce'), $fallback['height'], 'decimal'),
            $this->selectProfileField('fallback', 'weight_unit', __('Weight unit', 'yandex-delivery-for-woocommerce'), $fallback['weight_unit'], [ 'g' => 'g', 'kg' => 'kg', 'lbs' => 'lbs', 'oz' => 'oz' ]),
            $this->selectProfileField('fallback', 'dimension_unit', __('Dimension unit', 'yandex-delivery-for-woocommerce'), $fallback['dimension_unit'], [ 'mm' => 'mm', 'cm' => 'cm', 'm' => 'm', 'in' => 'in', 'yd' => 'yd' ]),
        ]);

        return $html;
    }

    /** @param string[] $fields */
    private function profileFieldset(string $legend, array $fields): string
    {
        return '<fieldset class="ydwc-profile-editor__group"><legend>' . self::escapeHtml($legend)
            . '</legend>' . implode('', $fields) . '</fieldset>';
    }

    private function checkboxProfileField(string $section, string $key, string $label, bool $checked): string
    {
        $name = $this->profileFieldKey($section, $key);

        return '<p class="ydwc-profile-editor__field ydwc-profile-editor__field--check"><input type="checkbox" name="'
            . self::escapeAttribute($name) . '" id="' . self::escapeAttribute($name) . '" value="1"'
            . ($checked ? ' checked="checked"' : '') . ' /><label for="' . self::escapeAttribute($name) . '">'
            . self::escapeHtml($label) . '</label></p>';
    }

    private function textProfileField(string $section, string $key, string $label, string $value, string $inputMode = 'text'): string
    {
        $name = $this->profileFieldKey($section, $key);
        $type = 'number' === $inputMode ? 'number' : 'text';

        return '<p class="ydwc-profile-editor__field"><label for="' . self::escapeAttribute($name) . '">'
            . self::escapeHtml($label) . '</label><input type="' . $type . '" name="'
            . self::escapeAttribute($name) . '" id="' . self::escapeAttribute($name) . '" value="'
            . self::escapeAttribute($value) . '" inputmode="' . self::escapeAttribute($inputMode)
            . '" autocomplete="off" /></p>';
    }

    /** @param array<string,mixed> $shipping */
    private function numberProfileField(string $key, string $label, array $shipping): string
    {
        return $this->textProfileField(
            'shipping',
            $key,
            $label,
            SettingsSchema::shippingInstanceDisplayValue($key, $shipping[ $key ]),
            'decimal',
        );
    }

    /** @param array<int|string, string> $options */
    private function selectProfileField(string $section, string $key, string $label, string $value, array $options): string
    {
        $name = $this->profileFieldKey($section, $key);
        $html = '<p class="ydwc-profile-editor__field"><label for="' . self::escapeAttribute($name) . '">'
            . self::escapeHtml($label) . '</label><select name="' . self::escapeAttribute($name) . '" id="'
            . self::escapeAttribute($name) . '">';
        foreach ($options as $optionValue => $optionLabel) {
            $html .= '<option value="' . self::escapeAttribute((string) $optionValue) . '"'
                . ((string) $optionValue === (string) $value ? ' selected="selected"' : '') . '>'
                . self::escapeHtml($optionLabel) . '</option>';
        }

        return $html . '</select></p>';
    }
    // phpcs:enable Generic.Files.LineLength.TooLong

    /**
     * @param array<string, mixed> $data
     */
    private function generateCanonicalNumberField(
        string $key,
        array $data,
        string $inputType,
        string $inputMode
    ): string {
        $definition = SettingsSchema::shippingInstanceDefinition();
        if (! isset($definition[ $key ])) {
            return '';
        }

        $default = $definition[ $key ]['default'];
        try {
            $value = SettingsSchema::shippingInstanceDisplayValue($key, $this->get_option($key, $default));
        } catch (InvalidArgumentException $exception) {
            $value = SettingsSchema::shippingInstanceDisplayValue($key, $default);
        }
        $fieldKey = $this->get_field_key($key);
        $attributes = '';
        if (isset($data['custom_attributes']) && is_array($data['custom_attributes'])) {
            foreach ($data['custom_attributes'] as $attribute => $attributeValue) {
                if (! preg_match('/^[a-z][a-z0-9_-]*$/D', (string) $attribute)) {
                    continue;
                }
                $attributes .= sprintf(
                    ' %s="%s"',
                    self::escapeAttribute((string) $attribute),
                    self::escapeAttribute((string) $attributeValue),
                );
            }
        }

        $title = (string) ($data['title'] ?? '');
        $description = (string) ($data['description'] ?? '');

        return sprintf(
            '<tr valign="top"><th scope="row" class="titledesc"><label for="%1$s">%2$s</label></th>'
            . '<td class="forminp"><fieldset><legend class="screen-reader-text"><span>%2$s</span></legend>'
            . '<input class="input-text regular-input" type="%3$s" name="%1$s" id="%1$s" value="%4$s" '
            . 'inputmode="%5$s" autocomplete="off"%6$s /><p class="description">%7$s</p></fieldset></td></tr>',
            self::escapeAttribute((string) $fieldKey),
            self::escapeHtml($title),
            self::escapeAttribute($inputType),
            self::escapeAttribute($value),
            self::escapeAttribute($inputMode),
            $attributes,
            self::escapeHtml($description),
        );
    }

    private static function escapeAttribute(string $value): string
    {
        return function_exists('esc_attr')
            ? (string) esc_attr($value)
            : htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }

    private static function escapeHtml(string $value): string
    {
        return function_exists('esc_html')
            ? (string) esc_html($value)
            : htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}
