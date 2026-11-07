<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Settings;

use InvalidArgumentException;

/** Safe read-only projection of one WooCommerce shipping-method instance. */
final class ShippingInstanceOverview
{
    /** @var int */ private $zoneId;
    /** @var int */ private $instanceId;
    /** @var string */ private $zoneName;
    /** @var string */ private $title;
    /** @var bool */ private $enabled;
    /** @var bool */ private $pickupEnabled;
    /** @var bool */ private $mapEnabled;

    public function __construct(
        int $zoneId,
        int $instanceId,
        string $zoneName,
        string $title,
        bool $enabled,
        bool $pickupEnabled,
        bool $mapEnabled
    ) {
        if (0 > $zoneId || 1 > $instanceId) {
            throw new InvalidArgumentException('Shipping instance identity is invalid.');
        }
        $this->zoneId = $zoneId;
        $this->instanceId = $instanceId;
        $this->zoneName = self::label($zoneName);
        $this->title = self::label($title);
        $this->enabled = $enabled;
        $this->pickupEnabled = $pickupEnabled;
        $this->mapEnabled = $mapEnabled;
    }

    public function zoneId(): int
    {
        return $this->zoneId;
    }

    public function instanceId(): int
    {
        return $this->instanceId;
    }

    public function zoneName(): string
    {
        return $this->zoneName;
    }

    public function title(): string
    {
        return $this->title;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function isPickupEnabled(): bool
    {
        return $this->pickupEnabled;
    }

    public function isMapEnabled(): bool
    {
        return $this->mapEnabled;
    }

    private static function label(string $value): string
    {
        $value = trim($value);
        if ('' === $value || 255 < strlen($value) || preg_match('/[\x00-\x1F\x7F]/', $value)) {
            throw new InvalidArgumentException('Shipping instance label is invalid.');
        }

        return $value;
    }
}
