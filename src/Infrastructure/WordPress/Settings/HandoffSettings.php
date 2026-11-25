<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Settings;

use InvalidArgumentException;
use RuntimeException;
use Yandex\Delivery\WooCommerce\Application\Warehouse\Context\CatalogDeliverySourceResolver;
use Yandex\Delivery\WooCommerce\Domain\Dto\WarehouseContext;
use Yandex\Delivery\WooCommerce\Domain\Model\Warehouse;
use Yandex\Delivery\WooCommerce\Ports\WarehouseRepository;

final class HandoffSettings
{
    public const DROPOFF = 'dropoff';
    public const COURIER = 'courier';
    public const SAVE_ACTION = 'ydwc_save_handoff';

    public const OPTION = 'ydwc_handoff';
    public const MIGRATED_POINT = 'ydwc_legacy_handoff_point';

    /**
     * The explicit choice always wins, even when an upgrade and a merchant save overlap.
     * Only the active default was the store-wide origin before this setting existed.
     *
     * @param callable():?Warehouse $findDefault
     */
    public function migrate(callable $findDefault): void
    {
        if (null !== get_option(self::OPTION, null) || null !== get_option(self::MIGRATED_POINT, null)) {
            return;
        }

        $default = $findDefault();
        $point = $default instanceof Warehouse && $default->isActive() && $default->isDefault()
            ? $default->getDropoffPointId()
            : null;
        add_option(self::MIGRATED_POINT, $point ?? '', '', false);
    }

    /** @return array{mode:?string,point_id:?string} */
    public function read(): array
    {
        $saved = get_option(self::OPTION, null);
        if (null !== $saved) {
            $mode = is_array($saved) ? ($saved['mode'] ?? null) : null;
            $point = is_array($saved) ? ($saved['point_id'] ?? null) : null;
            if (
                ! in_array($mode, [self::DROPOFF, self::COURIER], true)
                || (null !== $point && (! is_string($point) || '' === trim($point)))
                || (self::DROPOFF === $mode && null === $point)
            ) {
                throw new RuntimeException('Invalid merchant handoff settings.');
            }

            return ['mode' => $mode, 'point_id' => $point];
        }
        $point = $this->migratedPointId();

        return ['mode' => null === $point ? null : self::DROPOFF, 'point_id' => $point];
    }

    public function migratedPointId(): ?string
    {
        $point = get_option(self::MIGRATED_POINT, '');
        if (! is_string($point)) {
            throw new RuntimeException('Invalid migrated drop-off point.');
        }

        return '' === $point ? null : $point;
    }

    public function deliverySource(WarehouseRepository $warehouses, ?string $hint): WarehouseContext
    {
        $handoff = $this->read();
        if (null === $hint && self::DROPOFF === $handoff['mode'] && null !== $handoff['point_id']) {
            return WarehouseContext::standaloneDropoff($handoff['point_id']);
        }

        return (new CatalogDeliverySourceResolver($warehouses))->resolve($hint, self::COURIER === $handoff['mode']);
    }

    /** @param callable(string):array{point:array{id:string}} $resolvePoint Validates eligibility with the provider. */
    public function save(string $mode, ?string $pointId, callable $resolvePoint): void
    {
        if (! in_array($mode, [self::DROPOFF, self::COURIER], true)) {
            throw new InvalidArgumentException('Unknown merchant handoff method.');
        }
        $previous = get_option(self::OPTION, []);
        $previousPoint = $this->read()['point_id'];
        if (self::DROPOFF === $mode) {
            if (null === $pointId || '' === trim($pointId)) {
                throw new InvalidArgumentException('Select a drop-off point.');
            }
            $point = $resolvePoint($pointId);
            if ($point['point']['id'] !== $pointId) {
                throw new InvalidArgumentException('Invalid drop-off point.');
            }
        }
        $value = ['mode' => $mode, 'point_id' => self::DROPOFF === $mode ? $pointId : $previousPoint];
        update_option(self::OPTION, $value, false);
        if ($value !== get_option(self::OPTION)) {
            throw new RuntimeException('Handoff settings could not be saved.');
        }
        if ($value !== $previous && class_exists('WC_Cache_Helper')) {
            \WC_Cache_Helper::get_transient_version('shipping', true);
        }
    }
}
