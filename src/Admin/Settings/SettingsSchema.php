<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Settings;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Checkout\Policy\PaymentMethodMapping;
use Yandex\Delivery\WooCommerce\Domain\Policy\PaymentDecision;
use Yandex\Delivery\WooCommerce\Domain\Policy\PricingPolicy;
use Yandex\Delivery\WooCommerce\Security\Contour\ContourRegistry;
use Yandex\Delivery\WooCommerce\Security\Contour\MerchantIdRequirement;

/**
 * Versioned, non-secret settings contract used by the admin flows.
 *
 * Credentials are deliberately described, but never materialized here: their
 * storage and masking belong to the secret-storage boundary.
 */
final class SettingsSchema
{
    public const VERSION = 3;
    public const OPTION_NAME = 'yandex_delivery_settings';

    public const INSTANCE_TITLE = 'title';
    public const INSTANCE_COURIER_TITLE = 'courier_title';
    public const INSTANCE_PICKUP_TITLE = 'pickup_title';
    public const INSTANCE_COURIER_ENABLED = 'courier_enabled';
    public const INSTANCE_PICKUP_ENABLED = 'pickup_enabled';
    public const INSTANCE_MAP_ENABLED = 'map_enabled';
    public const INSTANCE_PICKUP_FILTERS_ENABLED = 'pickup_filters_enabled';
    public const INSTANCE_POSTPAY_ENABLED = 'postpay_enabled';
    public const INSTANCE_DEFAULT_PAYMENT_METHOD = 'default_payment_method';
    public const INSTANCE_FREE_SHIPPING_ENABLED = 'free_shipping_enabled';
    public const INSTANCE_FREE_SHIPPING_THRESHOLD_MINOR_UNITS = 'free_shipping_threshold_minor_units';
    public const INSTANCE_FIXED_MARKUP_MINOR_UNITS = 'fixed_markup_minor_units';
    public const INSTANCE_PERCENTAGE_MARKUP_BASIS_POINTS = 'percentage_markup_basis_points';
    public const INSTANCE_ROUNDING_STEP_MINOR_UNITS = 'rounding_step_minor_units';
    public const INSTANCE_ROUNDING_MODE = 'rounding_mode';
    public const INSTANCE_MINIMUM_PRICE_MINOR_UNITS = 'minimum_price_minor_units';
    public const INSTANCE_MAXIMUM_PRICE_MINOR_UNITS = 'maximum_price_minor_units';
    public const INSTANCE_DELIVERY_DAYS_OFFSET = 'delivery_days_offset';
    public const INSTANCE_COMBINE_ORDER_ITEMS = 'combine_order_items';

    public const MAX_DELIVERY_DAYS_OFFSET = 365;
    public const ROUNDING_DISABLED = 0;
    public const ROUNDING_STEPS_MINOR_UNITS = [ self::ROUNDING_DISABLED, 100, 500, 1000, 5000, 10000 ];

    /** @var ContourRegistry */
    private $contours;

    public function __construct(ContourRegistry $contours)
    {
        $this->contours = $contours;
    }

    /**
     * Return the settings shape and the single storage owner for every value.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'version' => self::VERSION,
            'global' => [
                'storage' => self::OPTION_NAME,
                'fields' => [
                    'contour' => [ 'type' => 'contour', 'writer' => 'connection_check' ],
                    'merchant_id' => [ 'type' => 'string', 'writer' => 'connection_check' ],
                    'maps_browser_key' => [ 'type' => 'string', 'writer' => 'connection_check' ],
                ],
            ],
            'delivery_token' => [
                'storage' => 'yandex_delivery_secrets',
                'writer' => 'connection_check',
                'secret' => true,
            ],
            'delivery_profile' => [
                'storage' => self::OPTION_NAME,
                'version' => DeliveryProfileCodec::SCHEMA_VERSION,
                'owner' => 'global_or_complete_instance_override',
                'fields' => DeliveryProfileCodec::defaults(),
            ],
            'payment_methods' => [
                'storage' => self::OPTION_NAME,
                'defaults' => PaymentMethodMapping::defaults(),
            ],
            'shipping_instance' => [
                'storage' => 'woocommerce_shipping_instance',
                'contract_version' => ShippingProfileInstanceDocumentCodec::CONTRACT_VERSION,
                'legacy_fields' => self::shippingInstanceDefinition(),
            ],
            'shipment_runtime' => [
                'storage' => self::OPTION_NAME,
                'version' => 1,
                'writers' => [ 'automation_form', 'catalog_form', 'technical_form', 'retention_form' ],
                'sections' => [ 'automation', 'catalog', 'technical', 'retention' ],
            ],
        ];
    }

    /**
     * Legacy flat instance schema retained for deterministic P64 migration and
     * compatibility with the existing WooCommerce form boundary.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function shippingInstanceDefinition(): array
    {
        return [
            self::INSTANCE_TITLE => [
                'type' => 'text',
                'default' => __('Yandex Delivery', 'yandex-delivery-for-woocommerce'),
                'title' => __('Method title', 'yandex-delivery-for-woocommerce'),
                'description' => __(
                    'Title shown to customers for this delivery method.',
                    'yandex-delivery-for-woocommerce',
                ),
            ],
            self::INSTANCE_COURIER_TITLE => [
                'type' => 'text',
                'default' => __('Yandex Delivery — Courier', 'yandex-delivery-for-woocommerce'),
                'title' => __('Courier customer name', 'yandex-delivery-for-woocommerce'),
                'description' => __('Name shown to customers for courier delivery.', 'yandex-delivery-for-woocommerce'),
            ],
            self::INSTANCE_PICKUP_TITLE => [
                'type' => 'text',
                'default' => __('Yandex Delivery — Pickup point', 'yandex-delivery-for-woocommerce'),
                'title' => __('Pickup customer name', 'yandex-delivery-for-woocommerce'),
                'description' => __(
                    'Name shown to customers for pickup-point delivery.',
                    'yandex-delivery-for-woocommerce',
                ),
            ],
            self::INSTANCE_COURIER_ENABLED => [
                'type' => 'yes_no',
                'default' => 'yes',
                'title' => __('Courier delivery', 'yandex-delivery-for-woocommerce'),
                'label' => __('Enable courier delivery', 'yandex-delivery-for-woocommerce'),
                'description' => __(
                    'Offer courier delivery for this shipping method.',
                    'yandex-delivery-for-woocommerce',
                ),
            ],
            self::INSTANCE_PICKUP_ENABLED => [
                'type' => 'yes_no',
                'default' => 'yes',
                'title' => __('Pickup delivery', 'yandex-delivery-for-woocommerce'),
                'label' => __('Enable pickup delivery', 'yandex-delivery-for-woocommerce'),
                'description' => __(
                    'Offer pickup delivery and the pickup-point picker for this shipping method.',
                    'yandex-delivery-for-woocommerce',
                ),
            ],
            self::INSTANCE_COMBINE_ORDER_ITEMS => [
                'type' => 'yes_no',
                'default' => 'yes',
                'title' => __('Combine order items into one shipping place', 'yandex-delivery-for-woocommerce'),
                'label' => __('Combine order items into one shipping place', 'yandex-delivery-for-woocommerce'),
                'description' => __(
                    'Sum weights; stack items along their shortest side per shipment. A manual plan takes priority.',
                    'yandex-delivery-for-woocommerce',
                ),
            ],
            self::INSTANCE_MAP_ENABLED => [
                'type' => 'yes_no',
                'default' => 'yes',
                'title' => __('Pickup map', 'yandex-delivery-for-woocommerce'),
                'label' => __('Show the pickup-point map', 'yandex-delivery-for-woocommerce'),
                'description' => __(
                    'When disabled, customers can still choose from the pickup-point list.',
                    'yandex-delivery-for-woocommerce',
                ),
            ],
            self::INSTANCE_PICKUP_FILTERS_ENABLED => [
                'type' => 'yes_no',
                'default' => 'yes',
                'title' => __('Pickup filters', 'yandex-delivery-for-woocommerce'),
                'label' => __('Show pickup-point filters', 'yandex-delivery-for-woocommerce'),
                'description' => __(
                    'Show customer filters without hiding the pickup-point list.',
                    'yandex-delivery-for-woocommerce',
                ),
            ],
            self::INSTANCE_POSTPAY_ENABLED => [
                'type' => 'yes_no',
                'default' => 'no',
                'title' => __('Payment on receipt', 'yandex-delivery-for-woocommerce'),
                'label' => __('Allow card payment on receipt', 'yandex-delivery-for-woocommerce'),
                'description' => __(
                    'Allow supported customers to pay by card when the order is received.',
                    'yandex-delivery-for-woocommerce',
                ),
            ],
            self::INSTANCE_DEFAULT_PAYMENT_METHOD => [
                'type' => 'payment_decision',
                'default' => PaymentDecision::PREPAID,
                'title' => __('Default payment method', 'yandex-delivery-for-woocommerce'),
                'description' => __(
                    'Used until the customer selects a supported WooCommerce payment method.',
                    'yandex-delivery-for-woocommerce',
                ),
                'options' => [
                    PaymentDecision::PREPAID => __('Prepaid', 'yandex-delivery-for-woocommerce'),
                    PaymentDecision::CARD_ON_RECEIPT => __('Card on receipt', 'yandex-delivery-for-woocommerce'),
                ],
            ],
            self::INSTANCE_FREE_SHIPPING_ENABLED => [
                'type' => 'yes_no',
                'default' => 'no',
                'title' => __('Free shipping', 'yandex-delivery-for-woocommerce'),
                'label' => __('Enable free shipping threshold', 'yandex-delivery-for-woocommerce'),
                'description' => __(
                    'The threshold is ignored while this option is disabled.',
                    'yandex-delivery-for-woocommerce',
                ),
            ],
            self::INSTANCE_FREE_SHIPPING_THRESHOLD_MINOR_UNITS => [
                'type' => 'money_minor_units',
                'default' => 0,
                'title' => __('Free shipping threshold', 'yandex-delivery-for-woocommerce'),
                'description' => __(
                    'Order item total after discounts and before taxes, in RUB.',
                    'yandex-delivery-for-woocommerce',
                ),
            ],
            self::INSTANCE_FIXED_MARKUP_MINOR_UNITS => [
                'type' => 'money_minor_units',
                'default' => 0,
                'title' => __('Fixed delivery markup', 'yandex-delivery-for-woocommerce'),
                'description' => __(
                    'Fixed amount added to the provider delivery price, in RUB.',
                    'yandex-delivery-for-woocommerce',
                ),
            ],
            self::INSTANCE_PERCENTAGE_MARKUP_BASIS_POINTS => [
                'type' => 'basis_points',
                'default' => 0,
                'maximum' => PricingPolicy::MAX_PERCENTAGE_MARKUP_BASIS_POINTS,
                'title' => __('Percentage delivery markup', 'yandex-delivery-for-woocommerce'),
                'description' => __(
                    'Percentage added to the provider delivery price, up to 1000%.',
                    'yandex-delivery-for-woocommerce',
                ),
            ],
            self::INSTANCE_ROUNDING_STEP_MINOR_UNITS => [
                'type' => 'rounding_step',
                'default' => self::ROUNDING_DISABLED,
                'title' => __('Delivery price rounding', 'yandex-delivery-for-woocommerce'),
                'description' => __(
                    'Round the marked-up delivery price to the selected RUB step.',
                    'yandex-delivery-for-woocommerce',
                ),
                'options' => [
                    self::ROUNDING_DISABLED => __('Disabled', 'yandex-delivery-for-woocommerce'),
                    100 => __('1 RUB', 'yandex-delivery-for-woocommerce'),
                    500 => __('5 RUB', 'yandex-delivery-for-woocommerce'),
                    1000 => __('10 RUB', 'yandex-delivery-for-woocommerce'),
                    5000 => __('50 RUB', 'yandex-delivery-for-woocommerce'),
                    10000 => __('100 RUB', 'yandex-delivery-for-woocommerce'),
                ],
            ],
            self::INSTANCE_ROUNDING_MODE => [
                'type' => 'rounding_mode',
                'default' => PricingPolicy::ROUND_NEAREST,
                'title' => __('Rounding mode', 'yandex-delivery-for-woocommerce'),
                'description' => __(
                    'Choose how a price between rounding steps is handled.',
                    'yandex-delivery-for-woocommerce',
                ),
                'options' => [
                    PricingPolicy::ROUND_UP => __('Up', 'yandex-delivery-for-woocommerce'),
                    PricingPolicy::ROUND_DOWN => __('Down', 'yandex-delivery-for-woocommerce'),
                    PricingPolicy::ROUND_NEAREST => __('Nearest', 'yandex-delivery-for-woocommerce'),
                ],
            ],
            self::INSTANCE_MINIMUM_PRICE_MINOR_UNITS => [
                'type' => 'money_minor_units',
                'default' => 0,
                'title' => __('Minimum delivery price', 'yandex-delivery-for-woocommerce'),
                'description' => __(
                    'Minimum customer delivery price in RUB. Enter 0 to disable this limit.',
                    'yandex-delivery-for-woocommerce',
                ),
            ],
            self::INSTANCE_MAXIMUM_PRICE_MINOR_UNITS => [
                'type' => 'money_minor_units',
                'default' => 0,
                'title' => __('Maximum delivery price', 'yandex-delivery-for-woocommerce'),
                'description' => __(
                    'Maximum customer delivery price in RUB. Enter 0 to disable this limit.',
                    'yandex-delivery-for-woocommerce',
                ),
            ],
            self::INSTANCE_DELIVERY_DAYS_OFFSET => [
                'type' => 'bounded_integer',
                'default' => 0,
                'maximum' => self::MAX_DELIVERY_DAYS_OFFSET,
                'title' => __('Delivery days offset', 'yandex-delivery-for-woocommerce'),
                'description' => __(
                    'Additional days added to every courier and pickup delivery estimate.',
                    'yandex-delivery-for-woocommerce',
                ),
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function shippingInstanceDefaults(): array
    {
        return ShippingInstanceSettingsCodec::defaults();
    }

    /**
     * Normalize values already expressed in their canonical persisted units.
     *
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    public static function normalizeShippingInstance(array $settings): array
    {
        return ShippingInstanceSettingsCodec::normalize($settings);
    }

    /**
     * Normalize WooCommerce form values expressed as RUB and percent decimals.
     *
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    public static function normalizeShippingInstanceForm(array $settings): array
    {
        return ShippingInstanceSettingsCodec::normalizeForm($settings);
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    public static function normalizeShippingInstanceFormValue(string $key, $value)
    {
        return ShippingInstanceSettingsCodec::normalizeFormValue($key, $value);
    }

    /** @param mixed $value */
    public static function shippingInstanceDisplayValue(string $key, $value): string
    {
        return ShippingInstanceSettingsCodec::displayValue($key, $value);
    }

    /**
     * Create a complete, safe-to-persist non-secret settings document.
     *
     * @return array<string, mixed>
     */
    public function defaults(): array
    {
        return [
            'schema_version' => self::VERSION,
            'global' => [
                'contour' => ContourRegistry::TEST,
                'merchant_id' => '',
                'maps_browser_key' => '',
            ],
            'delivery_profile' => DeliveryProfileCodec::defaults(),
            'payment_methods' => PaymentMethodMapping::defaults(),
        ];
    }

    /**
     * Normalize the allowlisted global document. Delivery profile values have
     * one active owner: this global document or one complete Woo instance override.
     *
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    public function normalize(array $settings): array
    {
        $paymentMethods = $settings['payment_methods'] ?? [];
        if (! is_array($paymentMethods)) {
            throw new InvalidArgumentException('Payment method settings must be a map.');
        }
        $global = isset($settings['global']) && is_array($settings['global'])
            ? $settings['global']
            : [];
        $contour = strtolower(trim((string) ($global['contour'] ?? ContourRegistry::TEST)));
        if (! $this->contours->has($contour)) {
            throw new InvalidArgumentException('Unknown API contour.');
        }

        $normalized = [
            'schema_version' => self::VERSION,
            'global' => [
                'contour' => $contour,
                'merchant_id' => $this->plainValue($global['merchant_id'] ?? '', 'Merchant ID', 191),
                'maps_browser_key' => $this->plainValue(
                    $global['maps_browser_key'] ?? '',
                    'Maps browser key',
                    512,
                ),
            ],
            'delivery_profile' => $this->deliveryProfile($settings),
            'payment_methods' => (new PaymentMethodMapping($paymentMethods))->toArray(),
        ];

        /*
         * Shipment runtime uses its own versioned codec and section-atomic
         * writer. Other global saves preserve that already validated document.
         */
        if (array_key_exists('shipment_runtime', $settings)) {
            if (! is_array($settings['shipment_runtime'])) {
                throw new InvalidArgumentException('Shipment runtime settings must be a map.');
            }
            $normalized['shipment_runtime'] = $settings['shipment_runtime'];
        }

        return $normalized;
    }

    /**
     * Schema v2 kept the physical fallback and item services in the shipment
     * runtime document. Seed those values into the first global delivery
     * profile without changing the independently owned runtime document.
     *
     * @param array<string,mixed> $settings
     * @return array<string,mixed>
     */
    private function deliveryProfile(array $settings): array
    {
        if (array_key_exists('delivery_profile', $settings)) {
            if (! is_array($settings['delivery_profile'])) {
                throw new InvalidArgumentException('Delivery profile settings must be a map.');
            }

            return DeliveryProfileCodec::normalize($settings['delivery_profile']);
        }

        $profile = DeliveryProfileCodec::defaults();
        $runtime = isset($settings['shipment_runtime']) && is_array($settings['shipment_runtime'])
            ? $settings['shipment_runtime']
            : [];
        foreach ([ 'product_physical_fallback', 'item_services' ] as $section) {
            if (! isset($runtime[ $section ]) || ! is_array($runtime[ $section ])) {
                continue;
            }
            $candidate = $profile;
            $candidate[ $section ] = $runtime[ $section ];
            try {
                $profile = DeliveryProfileCodec::normalize($candidate);
            } catch (InvalidArgumentException $exception) {
                // A malformed legacy subsection must not poison the new profile.
            }
        }

        return DeliveryProfileCodec::normalize($profile);
    }

    /**
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    public function withVerifiedConnection(array $settings, string $contour, string $merchantId): array
    {
        $normalized = $this->normalize($settings);
        $normalized['global']['contour'] = strtolower(trim($contour));
        $normalized['global']['merchant_id'] = $merchantId;

        $normalized = $this->normalize($normalized);
        $merchantContextAvailable = MerchantIdRequirement::isSatisfied(
            $normalized['global']['contour'],
            $normalized['global']['merchant_id'],
        );
        if (! $merchantContextAvailable) {
            throw new InvalidArgumentException('The optional merchant identifier is invalid.');
        }

        return $normalized;
    }

    /**
     * Settings-form saves own only the browser key. A direct options.php post
     * cannot replace the connection verified by the diagnostic action.
     *
     * @param array<string, mixed> $settings
     * @param mixed                $mapsBrowserKey
     * @return array<string, mixed>
     */
    public function withMapsBrowserKey(array $settings, $mapsBrowserKey): array
    {
        $normalized = $this->normalize($settings);
        $normalized['global']['maps_browser_key'] = $this->plainValue(
            $mapsBrowserKey,
            'Maps browser key',
            512,
        );

        return $normalized;
    }

    /** @param mixed $value */
    private function plainValue($value, string $label, int $maximumLength): string
    {
        if (! is_string($value)) {
            throw new InvalidArgumentException('The setting value must be a string.');
        }

        $value = trim($value);
        if (strlen($value) > $maximumLength || preg_match('/[\x00-\x1F\x7F]/', $value)) {
            throw new InvalidArgumentException('The setting value is invalid.');
        }

        return $value;
    }
}
