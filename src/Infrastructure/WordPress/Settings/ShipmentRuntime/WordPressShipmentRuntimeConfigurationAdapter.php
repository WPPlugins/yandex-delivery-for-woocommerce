<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Settings\ShipmentRuntime;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Application\Shipment\Runtime\ShipmentRuntimeConfiguration;

/**
 * Loads the strict shipment-runtime subset of the shared settings option.
 */
final class WordPressShipmentRuntimeConfigurationAdapter
{
    private const OPTION_NAME = 'yandex_delivery_settings';

    /** @var ShipmentRuntimeSettingsCodec */
    private $codec;

    public function __construct(?ShipmentRuntimeSettingsCodec $codec = null)
    {
        $this->codec = $codec ?? new ShipmentRuntimeSettingsCodec();
    }

    /**
     * @throws InvalidArgumentException When the shipment-runtime shape is unsafe.
     */
    public function load(): ShipmentRuntimeConfiguration
    {
        $absent  = new \stdClass();
        $settings = get_option(self::OPTION_NAME, $absent);

        if ($settings === $absent) {
            return $this->codec->defaults();
        }

        if (! is_array($settings)) {
            throw new InvalidArgumentException('The shared Yandex Delivery settings option must be an array.');
        }

        if (! array_key_exists('shipment_runtime', $settings)) {
            return $this->codec->defaults();
        }

        return $this->codec->fromRuntime($settings['shipment_runtime']);
    }
}
