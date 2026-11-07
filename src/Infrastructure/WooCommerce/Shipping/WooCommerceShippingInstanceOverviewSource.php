<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Shipping;

use Throwable;
use Yandex\Delivery\WooCommerce\Admin\Settings\ShippingInstanceOverview;
use Yandex\Delivery\WooCommerce\Admin\Settings\ShippingInstanceOverviewSource;
use Yandex\Delivery\WooCommerce\Checkout\Policy\EffectiveShippingSettings;

/** Read-only projection of canonical WooCommerce shipping-zone instances. */
final class WooCommerceShippingInstanceOverviewSource implements ShippingInstanceOverviewSource
{
    /** @var callable():array<int,array<string,mixed>> */
    private $zones;
    /** @var callable(int):EffectiveShippingSettings */
    private $effectiveSettings;

    /**
     * @param callable():array<int,array<string,mixed>>|null $zones
     * @param callable(int):EffectiveShippingSettings|null $effectiveSettings
     */
    public function __construct(?callable $zones = null, ?callable $effectiveSettings = null)
    {
        $this->zones = $zones ?? [ self::class, 'wordpressZones' ];
        $this->effectiveSettings = $effectiveSettings ?? static function (int $instanceId): EffectiveShippingSettings {
            return (new CheckoutInstanceSettingsReader())->readEffective((string) $instanceId);
        };
    }

    /** @return ShippingInstanceOverview[] */
    public function list(): array
    {
        try {
            $zones = call_user_func($this->zones);
        } catch (Throwable $exception) {
            return [];
        }
        if (! is_array($zones)) {
            return [];
        }

        $instances = [];
        foreach ($zones as $zone) {
            if (! is_array($zone)) {
                continue;
            }
            $zoneId = $this->positiveOrZero($zone['zone_id'] ?? null);
            $zoneName = $this->label($zone['zone_name'] ?? null, 'WooCommerce shipping zone');
            $methods = $zone['shipping_methods'] ?? null;
            if (null === $zoneId || ! is_array($methods)) {
                continue;
            }
            foreach ($methods as $method) {
                $instance = $this->instance($zoneId, $zoneName, $method);
                if (null === $instance) {
                    continue;
                }
                $key = $instance->zoneId() . ':' . $instance->instanceId();
                $instances[ $key ] = $instance;
            }
        }

        $instances = array_values($instances);
        usort($instances, static function (ShippingInstanceOverview $left, ShippingInstanceOverview $right): int {
            return [ $left->zoneId(), $left->instanceId() ] <=> [ $right->zoneId(), $right->instanceId() ];
        });

        return $instances;
    }

    /** @return array<int,array<string,mixed>> */
    private static function wordpressZones(): array
    {
        if (! class_exists('WC_Shipping_Zones') || ! is_callable([ 'WC_Shipping_Zones', 'get_zones' ])) {
            return [];
        }

        try {
            $zones = \WC_Shipping_Zones::get_zones('admin');
            if (! is_array($zones)) {
                return [];
            }
            if (is_callable([ 'WC_Shipping_Zones', 'get_zone' ])) {
                $rest = \WC_Shipping_Zones::get_zone(0);
                if (is_object($rest) && is_callable([ $rest, 'get_shipping_methods' ])) {
                    $methods = $rest->get_shipping_methods(true);
                    if (is_array($methods)) {
                        $zones[] = [
                            'zone_id' => 0,
                            'zone_name' => __(
                                'Locations not covered by your other zones',
                                'yandex-delivery-for-woocommerce',
                            ),
                            'shipping_methods' => $methods,
                        ];
                    }
                }
            }

            return array_values($zones);
        } catch (Throwable $exception) {
            return [];
        }
    }

    /** @param mixed $method */
    private function instance(int $zoneId, string $zoneName, $method): ?ShippingInstanceOverview
    {
        if (! is_object($method)) {
            return null;
        }

        try {
            $methodId = is_callable([ $method, 'get_method_id' ])
                ? $method->get_method_id()
                : (isset($method->id) ? $method->id : null);
            if (RateIds::METHOD !== $methodId) {
                return null;
            }
            $instanceId = is_callable([ $method, 'get_instance_id' ])
                ? $method->get_instance_id()
                : (isset($method->instance_id) ? $method->instance_id : null);
            if (! is_int($instanceId) || 1 > $instanceId) {
                return null;
            }

            $effective = call_user_func($this->effectiveSettings, $instanceId);
            if (! $effective instanceof EffectiveShippingSettings) {
                return null;
            }
            $checkout = $effective->getCheckoutSettings();
            $titles = [];
            if ($checkout->isCourierEnabled()) {
                $titles[] = $effective->getCourierTitle();
            }
            if ($checkout->isPickupEnabled()) {
                $titles[] = $effective->getPickupTitle();
            }
            $title = [] === $titles ? 'Yandex Delivery' : implode(' / ', $titles);
            $enabled = is_callable([ $method, 'is_enabled' ])
                ? (bool) $method->is_enabled()
                : 'yes' === $this->option($method, 'enabled', 'yes');

            return new ShippingInstanceOverview(
                $zoneId,
                $instanceId,
                $zoneName,
                $this->label($title, 'Yandex Delivery'),
                $enabled,
                $checkout->isPickupEnabled(),
                $checkout->isMapEnabled(),
            );
        } catch (Throwable $exception) {
            return null;
        }
    }

    /** @param mixed $method */
    private function option($method, string $key, string $default): string
    {
        if (! is_object($method) || ! is_callable([ $method, 'get_option' ])) {
            return $default;
        }
        $value = $method->get_option($key, $default);

        return is_string($value) ? $value : $default;
    }

    /** @param mixed $value */
    private function positiveOrZero($value): ?int
    {
        if (is_int($value)) {
            return 0 <= $value ? $value : null;
        }
        if (is_string($value) && ctype_digit($value)) {
            $integer = (int) $value;
            return (string) $integer === $value ? $integer : null;
        }

        return null;
    }

    /** @param mixed $value */
    private function label($value, string $fallback): string
    {
        if (! is_string($value) || '' === trim($value) || 255 < strlen(trim($value))) {
            return $fallback;
        }

        return trim($value);
    }
}
