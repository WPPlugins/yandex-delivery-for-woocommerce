<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Settings\ShipmentRuntime;

use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Yandex\Delivery\WooCommerce\Admin\Settings\SettingsSchema;
use Yandex\Delivery\WooCommerce\Application\Shipment\Runtime\ShipmentRuntimeConfiguration;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Concurrency\WpLock;
use Yandex\Delivery\WooCommerce\Ports\Lock;

/** Atomically replaces one validated runtime-settings section. */
final class WordPressShipmentRuntimeSettingsWriter
{
    private const LOCK_KEY = 'shipment-runtime-settings';
    private const LOCK_TTL_SECONDS = 15;

    /** @var SettingsSchema */ private $settings;
    /** @var ShipmentRuntimeSettingsCodec */ private $codec;
    /** @var Lock */ private $lock;
    /** @var callable */ private $getOption;
    /** @var callable */ private $updateOption;

    public function __construct(
        SettingsSchema $settings,
        ?ShipmentRuntimeSettingsCodec $codec = null,
        ?Lock $lock = null,
        ?callable $getOption = null,
        ?callable $updateOption = null
    ) {
        $this->settings = $settings;
        $this->codec = $codec ?? new ShipmentRuntimeSettingsCodec();
        $this->lock = $lock ?? new WpLock();
        $this->getOption = $getOption ?? 'get_option';
        $this->updateOption = $updateOption ?? 'update_option';
    }

    public function read(): ShipmentRuntimeConfiguration
    {
        return $this->codec->fromSettings($this->settingsDocument());
    }

    /**
     * @param array<string,mixed> $form
     */
    public function save(string $section, array $form): ShipmentRuntimeConfiguration
    {
        if (! $this->lock->acquire(self::LOCK_KEY, self::LOCK_TTL_SECONDS)) {
            throw new RuntimeException('Runtime settings are being changed by another request.');
        }

        try {
            $stored = $this->settingsDocument();
            $current = $this->codec->fromSettings($stored);
            $next = $this->codec->withSection($current, $section, $form);
            $nextSettings = $this->settings->normalize($stored);
            $nextSettings['shipment_runtime'] = $this->codec->toPersistedArray($next);

            if ($stored === $nextSettings) {
                return $next;
            }
            if (! is_callable($this->updateOption)) {
                throw new LogicException('WordPress option storage is unavailable.');
            }
            $updated = call_user_func(
                $this->updateOption,
                SettingsSchema::OPTION_NAME,
                $nextSettings,
                false,
            );
            if (true !== $updated && $nextSettings !== $this->storedOption(null)) {
                throw new LogicException('Canonical shipment runtime settings could not be saved.');
            }

            return $next;
        } finally {
            $this->lock->release(self::LOCK_KEY);
        }
    }

    /** @return array<string,mixed> */
    private function settingsDocument(): array
    {
        $absent = new \stdClass();
        $stored = $this->storedOption($absent);
        if ($stored === $absent) {
            return $this->settings->defaults();
        }
        if (! is_array($stored)) {
            throw new InvalidArgumentException('The shared Yandex Delivery settings option must be an array.');
        }

        return $stored;
    }

    /**
     * @param mixed $fallback
     * @return mixed
     */
    private function storedOption($fallback)
    {
        if (! is_callable($this->getOption)) {
            throw new LogicException('WordPress option storage is unavailable.');
        }

        return call_user_func($this->getOption, SettingsSchema::OPTION_NAME, $fallback);
    }
}
