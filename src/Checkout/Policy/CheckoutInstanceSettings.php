<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Checkout\Policy;

use Yandex\Delivery\WooCommerce\Admin\Settings\ShippingInstanceSettingsCodec;
use Yandex\Delivery\WooCommerce\Admin\Settings\SettingsSchema;
use Yandex\Delivery\WooCommerce\Domain\Policy\PaymentDecision;

/**
 * Immutable checkout view of one selected shipping-method instance.
 */
final class CheckoutInstanceSettings
{
    private const REVISION_VERSION = 'checkout-instance-settings-v1';

    /** @var bool */
    private $courierEnabled;

    /** @var bool */
    private $pickupEnabled;

    /** @var bool */
    private $mapEnabled;

    /** @var bool */
    private $pickupFiltersEnabled;

    /** @var bool */
    private $postpayEnabled;

    private bool $combineOrderItems;

    /** @var PaymentDecision */
    private $defaultPaymentDecision;

    /** @var bool */
    private $freeShippingEnabled;

    /** @var int */
    private $freeShippingThresholdMinorUnits;

    /** @var int */
    private $fixedMarkupMinorUnits;

    /** @var int */
    private $percentageMarkupBasisPoints;

    /** @var int */
    private $roundingStepMinorUnits;

    /** @var string */
    private $roundingMode;

    /** @var int */
    private $minimumPriceMinorUnits;

    /** @var int */
    private $maximumPriceMinorUnits;

    /** @var int */
    private $deliveryDaysOffset;

    /** @var string */
    private $revision;

    /** @param array<string, mixed> $normalized */
    private function __construct(array $normalized, ?string $revision = null)
    {
        $this->courierEnabled = 'yes' === $normalized[ SettingsSchema::INSTANCE_COURIER_ENABLED ];
        $this->pickupEnabled = 'yes' === $normalized[ SettingsSchema::INSTANCE_PICKUP_ENABLED ];
        $this->mapEnabled = 'yes' === $normalized[ SettingsSchema::INSTANCE_MAP_ENABLED ];
        $this->pickupFiltersEnabled = 'yes' === $normalized[
            SettingsSchema::INSTANCE_PICKUP_FILTERS_ENABLED
        ];
        $this->postpayEnabled = 'yes' === $normalized[ SettingsSchema::INSTANCE_POSTPAY_ENABLED ];
        $this->combineOrderItems = 'yes' === $normalized[ SettingsSchema::INSTANCE_COMBINE_ORDER_ITEMS ];
        $this->defaultPaymentDecision = new PaymentDecision(
            $normalized[ SettingsSchema::INSTANCE_DEFAULT_PAYMENT_METHOD ],
        );
        $this->freeShippingEnabled = 'yes' === $normalized[
            SettingsSchema::INSTANCE_FREE_SHIPPING_ENABLED
        ];
        $this->freeShippingThresholdMinorUnits = $normalized[
            SettingsSchema::INSTANCE_FREE_SHIPPING_THRESHOLD_MINOR_UNITS
        ];
        $this->fixedMarkupMinorUnits = $normalized[ SettingsSchema::INSTANCE_FIXED_MARKUP_MINOR_UNITS ];
        $this->percentageMarkupBasisPoints = $normalized[
            SettingsSchema::INSTANCE_PERCENTAGE_MARKUP_BASIS_POINTS
        ];
        $this->roundingStepMinorUnits = $normalized[ SettingsSchema::INSTANCE_ROUNDING_STEP_MINOR_UNITS ];
        $this->roundingMode = $normalized[ SettingsSchema::INSTANCE_ROUNDING_MODE ];
        $this->minimumPriceMinorUnits = $normalized[ SettingsSchema::INSTANCE_MINIMUM_PRICE_MINOR_UNITS ];
        $this->maximumPriceMinorUnits = $normalized[ SettingsSchema::INSTANCE_MAXIMUM_PRICE_MINOR_UNITS ];
        $this->deliveryDaysOffset = $normalized[ SettingsSchema::INSTANCE_DELIVERY_DAYS_OFFSET ];
        $this->revision = null === $revision ? self::revisionFor($normalized) : $revision;
    }

    /**
     * Consume values already expressed in SettingsSchema's persisted units.
     *
     * @param array<string, mixed> $settings
     */
    public static function fromArray(array $settings): self
    {
        $normalized = ShippingInstanceSettingsCodec::normalize($settings);

        return new self($normalized);
    }

    /**
     * Consume a resolved profile while preserving its canonical effective
     * fingerprint as the checkout/evidence revision.
     *
     * @param array<string, mixed> $settings
     */
    public static function fromResolvedArray(array $settings, string $revision): self
    {
        if ('' === $revision) {
            throw new \InvalidArgumentException('An effective settings revision is required.');
        }

        return new self(ShippingInstanceSettingsCodec::normalize($settings), $revision);
    }

    public function isCourierEnabled(): bool
    {
        return $this->courierEnabled;
    }

    public function isPickupEnabled(): bool
    {
        return $this->pickupEnabled;
    }

    public function isMapEnabled(): bool
    {
        return $this->mapEnabled;
    }

    public function arePickupFiltersEnabled(): bool
    {
        return $this->pickupFiltersEnabled;
    }

    public function isPostpayEnabled(): bool
    {
        return $this->postpayEnabled;
    }

    public function shouldCombineOrderItems(): bool
    {
        return $this->combineOrderItems;
    }

    public function getDefaultPaymentDecision(): PaymentDecision
    {
        return $this->defaultPaymentDecision;
    }

    public function isFreeShippingEnabled(): bool
    {
        return $this->freeShippingEnabled;
    }

    public function getFreeShippingThresholdMinorUnits(): int
    {
        return $this->freeShippingThresholdMinorUnits;
    }

    public function getFixedMarkupMinorUnits(): int
    {
        return $this->fixedMarkupMinorUnits;
    }

    public function getPercentageMarkupBasisPoints(): int
    {
        return $this->percentageMarkupBasisPoints;
    }

    public function getRoundingStepMinorUnits(): int
    {
        return $this->roundingStepMinorUnits;
    }

    public function getRoundingMode(): string
    {
        return $this->roundingMode;
    }

    public function getMinimumPriceMinorUnits(): int
    {
        return $this->minimumPriceMinorUnits;
    }

    public function getMaximumPriceMinorUnits(): int
    {
        return $this->maximumPriceMinorUnits;
    }

    public function getDeliveryDaysOffset(): int
    {
        return $this->deliveryDaysOffset;
    }

    public function getRevision(): string
    {
        return $this->revision;
    }

    /** @param array<string, mixed> $normalized */
    private static function revisionFor(array $normalized): string
    {
        unset($normalized[ SettingsSchema::INSTANCE_TITLE ]);

        return self::REVISION_VERSION . ':' . hash(
            'sha256',
            self::REVISION_VERSION . "\n" . serialize($normalized),
        );
    }
}
