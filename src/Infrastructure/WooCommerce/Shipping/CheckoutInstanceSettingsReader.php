<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Shipping;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Admin\Settings\SettingsSchema;
use Yandex\Delivery\WooCommerce\Admin\Settings\ShippingProfileInstanceDocumentCodec;
use Yandex\Delivery\WooCommerce\Checkout\Policy\EffectiveShippingSettings;
use Yandex\Delivery\WooCommerce\Checkout\Policy\EffectiveShippingSettingsResolver;
use Yandex\Delivery\WooCommerce\Checkout\Policy\CheckoutInstanceSettings;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Settings\DeliveryProfile\WordPressDeliveryProfileMigration;

/** Reads the canonical Woo shipping-method instance option for checkout. */
final class CheckoutInstanceSettingsReader
{
    /** @var EffectiveShippingSettingsResolver */
    private $resolver;

    /** @param callable|null $optionReader Receives an option name and default. */
    public function __construct(?callable $optionReader = null)
    {
        $optionReader = $optionReader ?? static function (string $name, $default) {
            if (! function_exists('get_option')) {
                return $default;
            }

            return get_option($name, $default);
        };
        $this->resolver = new EffectiveShippingSettingsResolver(
            static function () use ($optionReader): array {
                $settings = call_user_func($optionReader, SettingsSchema::OPTION_NAME, null);
                if (
                    ! is_array($settings)
                    || ! isset($settings['delivery_profile'])
                    || ! is_array($settings['delivery_profile'])
                ) {
                    throw new InvalidArgumentException('Global delivery profile is unavailable.');
                }

                return $settings['delivery_profile'];
            },
            static function (int $instanceId) use ($optionReader): array {
                $document = call_user_func(
                    $optionReader,
                    'woocommerce_' . RateIds::METHOD . '_' . $instanceId . '_settings',
                    null,
                );
                if (null === $document) {
                    $state = call_user_func(
                        $optionReader,
                        WordPressDeliveryProfileMigration::STATE_OPTION,
                        null,
                    );
                    if (
                        is_array($state)
                        && in_array(
                            $state['schema_version'] ?? null,
                            [ 1, WordPressDeliveryProfileMigration::STATE_VERSION ],
                            true,
                        )
                        && 'complete' === ($state['status'] ?? null)
                    ) {
                        return ShippingProfileInstanceDocumentCodec::inheriting();
                    }
                }
                if (! is_array($document)) {
                    throw new InvalidArgumentException('Shipping profile instance document is unavailable.');
                }

                return $document;
            },
        );
    }

    public function read(string $instanceId): CheckoutInstanceSettings
    {
        if (! ctype_digit($instanceId) || 1 > (int) $instanceId) {
            throw new InvalidArgumentException('A positive shipping-method instance ID is required.');
        }

        return $this->readEffective($instanceId)->getCheckoutSettings();
    }

    public function readEffective(string $instanceId): EffectiveShippingSettings
    {
        if (! ctype_digit($instanceId) || 1 > (int) $instanceId) {
            throw new InvalidArgumentException('A positive shipping-method instance ID is required.');
        }

        return $this->resolver->resolve((int) $instanceId);
    }
}
