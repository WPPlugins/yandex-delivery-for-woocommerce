<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Composition\Admin;

use Throwable;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Settings\HandoffSettings;
use Yandex\Delivery\WooCommerce\Admin\Secrets\SecretStorage;
use Yandex\Delivery\WooCommerce\Admin\Secrets\SecretStore;
use Yandex\Delivery\WooCommerce\Admin\Secrets\WordPressOptionSecretStorage;
use Yandex\Delivery\WooCommerce\Admin\Settings\SettingsOverview;
use Yandex\Delivery\WooCommerce\Admin\Settings\SettingsOverviewSource;
use Yandex\Delivery\WooCommerce\Admin\Settings\ShippingInstanceOverviewSource;
use Yandex\Delivery\WooCommerce\Domain\Model\Warehouse;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Shipping\WooCommerceShippingInstanceOverviewSource;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\ActionScheduler\Core\ActionSchedulerReadiness;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\ActionScheduler\Core\WordPressActionSchedulerReadiness;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\Warehouse\DatabaseWarehouseRepository;
use Yandex\Delivery\WooCommerce\Security\Contour\MerchantIdRequirement;

/** Fail-closed adapter over the canonical site-scoped settings owners. */
final class WordPressSettingsOverviewSource implements SettingsOverviewSource
{
    /** @var SecretStorage */ private $secrets;
    /** @var ShippingInstanceOverviewSource */ private $shippingInstances;
    /** @var ActionSchedulerReadiness */ private $backgroundTasks;
    /** @var callable():(bool|Warehouse|null) */ private $activeDefaultWarehouse;

    /** @param callable():(bool|Warehouse|null) $activeDefaultWarehouse */
    public function __construct(
        SecretStorage $secrets,
        ShippingInstanceOverviewSource $shippingInstances,
        ActionSchedulerReadiness $backgroundTasks,
        callable $activeDefaultWarehouse
    ) {
        $this->secrets = $secrets;
        $this->shippingInstances = $shippingInstances;
        $this->backgroundTasks = $backgroundTasks;
        $this->activeDefaultWarehouse = $activeDefaultWarehouse;
    }

    public static function forWordPress(\wpdb $wpdb): self
    {
        return new self(
            new WordPressOptionSecretStorage(),
            new WooCommerceShippingInstanceOverviewSource(),
            new WordPressActionSchedulerReadiness(),
            static function () use ($wpdb): ?Warehouse {
                return (new DatabaseWarehouseRepository($wpdb))->findDefault();
            },
        );
    }

    /** @param array<string,mixed> $settings */
    public function read(array $settings): SettingsOverview
    {
        $global = isset($settings['global']) && is_array($settings['global']) ? $settings['global'] : [];
        $merchantId = isset($global['merchant_id']) && is_string($global['merchant_id'])
            ? trim($global['merchant_id'])
            : '';
        $contour = isset($global['contour']) && is_string($global['contour'])
            ? $global['contour']
            : '';
        $mapsKey = isset($global['maps_browser_key']) && is_string($global['maps_browser_key'])
            ? trim($global['maps_browser_key'])
            : '';

        $tokenConfigured = false;
        try {
            $secrets = $this->secrets->read();
            $tokenConfigured = isset($secrets[ SecretStore::DELIVERY_API_TOKEN ])
                && '' !== $secrets[ SecretStore::DELIVERY_API_TOKEN ];
        } catch (Throwable $exception) {
            $tokenConfigured = false;
        }

        $defaultWarehouseStationId = null;
        $defaultWarehouseName = null;
        try {
            $defaultWarehouse = call_user_func($this->activeDefaultWarehouse);
            $activeDefaultWarehouse = $defaultWarehouse instanceof Warehouse
                ? $defaultWarehouse->isActive() && $defaultWarehouse->isDefault()
                : (bool) $defaultWarehouse;
            if ($activeDefaultWarehouse && $defaultWarehouse instanceof Warehouse) {
                $defaultWarehouseStationId = $defaultWarehouse->getPlatformStationId();
                $defaultWarehouseName = $defaultWarehouse->getName();
            }
        } catch (Throwable $exception) {
            $activeDefaultWarehouse = false;
        }
        try {
            $instances = $this->shippingInstances->list();
        } catch (Throwable $exception) {
            $instances = [];
        }
        try {
            $backgroundTasks = $this->backgroundTasks->isInitialized();
        } catch (Throwable $exception) {
            $backgroundTasks = false;
        }

        $handoff = (new HandoffSettings())->read();

        return new SettingsOverview(
            MerchantIdRequirement::isSatisfied($contour, $merchantId) && $tokenConfigured,
            $activeDefaultWarehouse,
            $instances,
            '' !== $mapsKey,
            $backgroundTasks,
            $defaultWarehouseStationId,
            $defaultWarehouseName,
            HandoffSettings::DROPOFF === $handoff['mode'] || (null === $handoff['mode'] && ! $activeDefaultWarehouse),
            $handoff['point_id'],
        );
    }
}
