<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Settings;

use InvalidArgumentException;

/** Immutable settings-page snapshot assembled only from canonical owners. */
final class SettingsOverview
{
    public const MAP_MODE_MAP = 'map';
    public const MAP_MODE_LIST_ONLY = 'list_only';
    public const MAP_MODE_NOT_REQUIRED = 'not_required';
    public const MAP_MODE_MISSING = 'missing';

    /** @var bool */ private $connectionConfigured;
    /** @var bool */ private $activeDefaultWarehouse;
    /** @var ShippingInstanceOverview[] */ private $instances;
    /** @var bool */ private $mapsKeyConfigured;
    /** @var bool */ private $backgroundTasksAvailable;
    /** @var string|null */ private $defaultWarehouseStationId;
    /** @var string|null */ private $defaultWarehouseName;
    /** @var bool */ private $selfDropoff;
    /** @var string|null */ private $dropoffPointId;

    /** @param ShippingInstanceOverview[] $instances */
    public function __construct(
        bool $connectionConfigured,
        bool $activeDefaultWarehouse,
        array $instances,
        bool $mapsKeyConfigured,
        bool $backgroundTasksAvailable,
        ?string $defaultWarehouseStationId = null,
        ?string $defaultWarehouseName = null,
        bool $selfDropoff = false,
        ?string $dropoffPointId = null
    ) {
        foreach ($instances as $instance) {
            if (! $instance instanceof ShippingInstanceOverview) {
                throw new InvalidArgumentException('Settings overview instance is invalid.');
            }
        }
        $this->connectionConfigured = $connectionConfigured;
        $this->activeDefaultWarehouse = $activeDefaultWarehouse;
        $this->instances = array_values($instances);
        $this->mapsKeyConfigured = $mapsKeyConfigured;
        $this->backgroundTasksAvailable = $backgroundTasksAvailable;
        $this->defaultWarehouseStationId = $defaultWarehouseStationId;
        $this->defaultWarehouseName = $defaultWarehouseName;
        $this->selfDropoff = $selfDropoff;
        $this->dropoffPointId = $dropoffPointId;
    }

    public function isConnectionConfigured(): bool
    {
        return $this->connectionConfigured;
    }

    public function usesSelfDropoff(): bool
    {
        return $this->selfDropoff;
    }

    public function dropoffPointId(): ?string
    {
        return $this->dropoffPointId;
    }

    public function hasDeliverySource(): bool
    {
        return $this->selfDropoff ? null !== $this->dropoffPointId : $this->activeDefaultWarehouse;
    }

    public function hasActiveDefaultWarehouse(): bool
    {
        return $this->activeDefaultWarehouse;
    }

    public function defaultWarehouseStationId(): ?string
    {
        return $this->defaultWarehouseStationId;
    }

    public function defaultWarehouseName(): ?string
    {
        return $this->defaultWarehouseName;
    }

    /** @return ShippingInstanceOverview[] */
    public function instances(): array
    {
        return $this->instances;
    }

    public function hasEnabledShippingInstance(): bool
    {
        foreach ($this->instances as $instance) {
            if ($instance->isEnabled()) {
                return true;
            }
        }

        return false;
    }

    public function mapMode(): string
    {
        if ($this->mapsKeyConfigured) {
            return self::MAP_MODE_MAP;
        }

        $enabled = array_values(array_filter(
            $this->instances,
            static function (ShippingInstanceOverview $instance): bool {
                return $instance->isEnabled();
            },
        ));
        if ([] === $enabled) {
            return self::MAP_MODE_MISSING;
        }

        $pickup = array_values(array_filter(
            $enabled,
            static function (ShippingInstanceOverview $instance): bool {
                return $instance->isPickupEnabled();
            },
        ));
        if ([] === $pickup) {
            return self::MAP_MODE_NOT_REQUIRED;
        }

        foreach ($pickup as $instance) {
            if ($instance->isMapEnabled()) {
                return self::MAP_MODE_MISSING;
            }
        }

        return self::MAP_MODE_LIST_ONLY;
    }

    public function isPickupPresentationReady(): bool
    {
        return self::MAP_MODE_MISSING !== $this->mapMode();
    }

    public function areBackgroundTasksAvailable(): bool
    {
        return $this->backgroundTasksAvailable;
    }

    public function isReady(): bool
    {
        return $this->isConnectionConfigured()
            && $this->hasDeliverySource()
            && $this->hasEnabledShippingInstance()
            && $this->isPickupPresentationReady()
            && $this->areBackgroundTasksAvailable();
    }
}
