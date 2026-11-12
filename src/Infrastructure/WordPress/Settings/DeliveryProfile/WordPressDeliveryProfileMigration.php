<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Settings\DeliveryProfile;

use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Yandex\Delivery\WooCommerce\Admin\Settings\DeliveryProfileCodec;
use Yandex\Delivery\WooCommerce\Admin\Settings\SettingsSchema;
use Yandex\Delivery\WooCommerce\Admin\Settings\ShippingInstanceSettingsCodec;
use Yandex\Delivery\WooCommerce\Admin\Settings\ShippingProfileInstanceDocumentCodec;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Shipping\RateIds;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Concurrency\WpLock;
use Yandex\Delivery\WooCommerce\Ports\Lock;
use Yandex\Delivery\WooCommerce\Security\Contour\ContourRegistry;

/** Resumable cutover to inherited profiles, retaining old zone values as dormant overrides. */
final class WordPressDeliveryProfileMigration
{
    public const STATE_OPTION = 'ydwc_delivery_profile_instance_migration_v1';

    public const STATE_VERSION = 2;
    private const STATUS_IN_PROGRESS = 'in_progress';
    private const STATUS_COMPLETE = 'complete';
    private const LOCK_KEY = 'delivery-profile-instance-migration-v1';
    private const LOCK_TTL_SECONDS = 30;

    /** @var SettingsSchema */ private $settings;
    /** @var callable */ private $instanceIds;
    /** @var callable */ private $readOption;
    /** @var callable */ private $writeOption;
    /** @var Lock */ private $lock;
    /** @var bool */ private $registered = false;

    /**
     * @param callable $instanceIds Returns every existing Yandex Delivery instance ID.
     * @param callable $readOption  Receives an option name and default.
     * @param callable $writeOption Receives an option name, value and autoload flag.
     */
    public function __construct(
        SettingsSchema $settings,
        callable $instanceIds,
        callable $readOption,
        callable $writeOption,
        Lock $lock
    ) {
        $this->settings = $settings;
        $this->instanceIds = $instanceIds;
        $this->readOption = $readOption;
        $this->writeOption = $writeOption;
        $this->lock = $lock;
    }

    public static function forWordPress(): self
    {
        return new self(
            new SettingsSchema(ContourRegistry::createDefault()),
            [ self::class, 'wordpressInstanceIds' ],
            'get_option',
            'update_option',
            new WpLock(),
        );
    }

    public function register(): void
    {
        if ($this->registered) {
            return;
        }
        if (! function_exists('add_action')) {
            throw new RuntimeException('WordPress actions are unavailable for delivery profile migration.');
        }

        add_action('woocommerce_shipping_zone_method_added', [ $this, 'shippingZoneMethodAdded' ], 10, 3);
        $this->registered = true;
    }

    /** Returns false only when another migration worker owns the lease. */
    public function run(): bool
    {
        if (! $this->lock->acquire(self::LOCK_KEY, self::LOCK_TTL_SECONDS)) {
            return false;
        }

        try {
            $globalProfile = $this->migrateGlobalSettings();
            $state = $this->state();
            // Version 1 enabled overrides implicitly. Reset existing zones once;
            // later, explicitly selected overrides must survive ordinary requests.
            if (null === $state || 1 === $state['schema_version']) {
                $state = [
                    'schema_version' => self::STATE_VERSION,
                    'status' => self::STATUS_IN_PROGRESS,
                    'legacy_instance_ids' => $this->normalizedInstanceIds(
                        call_user_func($this->instanceIds),
                    ),
                ];
                $this->persistExact(self::STATE_OPTION, $state, false);
            }
            if (self::STATUS_COMPLETE === $state['status']) {
                return true;
            }

            foreach ($state['legacy_instance_ids'] as $instanceId) {
                $this->migrateInstanceToInheritance($instanceId, $globalProfile);
            }
            foreach ($state['legacy_instance_ids'] as $instanceId) {
                $this->strictInstanceDocument($instanceId);
            }

            $state['status'] = self::STATUS_COMPLETE;
            $this->persistExact(self::STATE_OPTION, $state, false);

            return true;
        } finally {
            $this->lock->release(self::LOCK_KEY);
        }
    }

    /**
     * @param mixed $instanceId
     * @param mixed $methodId
     * @param mixed $zoneId
     */
    public function shippingZoneMethodAdded($instanceId, $methodId, $zoneId): void
    {
        unset($zoneId);
        if (RateIds::METHOD !== $methodId || ! is_int($instanceId) || 1 > $instanceId) {
            return;
        }

        $stored = $this->option(self::instanceOptionName($instanceId), null);
        if (is_array($stored) && $this->isStrictDocument($stored)) {
            return;
        }

        $this->persistExact(
            self::instanceOptionName($instanceId),
            ShippingProfileInstanceDocumentCodec::inheriting(),
            true,
        );
    }

    /** @return int[] */
    public static function wordpressInstanceIds(): array
    {
        if (! class_exists('WC_Shipping_Zones') || ! is_callable([ 'WC_Shipping_Zones', 'get_zones' ])) {
            throw new RuntimeException('WooCommerce shipping zones are unavailable for delivery profile migration.');
        }

        $zones = \WC_Shipping_Zones::get_zones('admin');
        if (! is_array($zones)) {
            throw new RuntimeException('WooCommerce shipping zones returned a malformed collection.');
        }
        if (is_callable([ 'WC_Shipping_Zones', 'get_zone' ])) {
            $rest = \WC_Shipping_Zones::get_zone(0);
            if (! is_object($rest) || ! is_callable([ $rest, 'get_shipping_methods' ])) {
                throw new RuntimeException('The WooCommerce rest-of-world shipping zone is unavailable.');
            }
            $methods = $rest->get_shipping_methods(false);
            if (! is_array($methods)) {
                throw new RuntimeException('The WooCommerce rest-of-world shipping methods are malformed.');
            }
            $zones[] = [ 'shipping_methods' => $methods ];
        }

        $ids = [];
        foreach ($zones as $zone) {
            if (! is_array($zone) || ! isset($zone['shipping_methods']) || ! is_array($zone['shipping_methods'])) {
                throw new RuntimeException('A WooCommerce shipping zone is malformed.');
            }
            foreach ($zone['shipping_methods'] as $method) {
                if (! is_object($method)) {
                    throw new RuntimeException('A WooCommerce shipping method is malformed.');
                }
                $methodId = is_callable([ $method, 'get_method_id' ])
                    ? $method->get_method_id()
                    : ($method->id ?? null);
                if (RateIds::METHOD !== $methodId) {
                    continue;
                }
                $instanceId = is_callable([ $method, 'get_instance_id' ])
                    ? $method->get_instance_id()
                    : ($method->instance_id ?? null);
                if (! is_int($instanceId) || 1 > $instanceId) {
                    throw new RuntimeException('A Yandex Delivery shipping instance ID is invalid.');
                }
                $ids[] = $instanceId;
            }
        }

        $ids = array_values(array_unique($ids));
        sort($ids, SORT_NUMERIC);

        return $ids;
    }

    /** @return array<string,mixed> */
    private function migrateGlobalSettings(): array
    {
        $absent = new \stdClass();
        $stored = $this->option(SettingsSchema::OPTION_NAME, $absent);
        if ($absent !== $stored && ! is_array($stored)) {
            throw new RuntimeException('Canonical Yandex Delivery settings are malformed.');
        }
        $rawSettings = is_array($stored) ? $stored : [];
        $normalized = $this->settings->normalize($rawSettings);
        if ($stored !== $normalized) {
            $this->persistExact(SettingsSchema::OPTION_NAME, $normalized, false);
        }

        return $normalized['delivery_profile'];
    }

    /** @return array{schema_version:int,status:string,legacy_instance_ids:int[]}|null */
    private function state(): ?array
    {
        $absent = new \stdClass();
        $state = $this->option(self::STATE_OPTION, $absent);
        if ($absent === $state) {
            return null;
        }
        $stateKeys = [ 'schema_version', 'status', 'legacy_instance_ids' ];
        if (
            ! is_array($state)
            || array_diff(array_keys($state), $stateKeys)
            || array_diff($stateKeys, array_keys($state))
        ) {
            throw new RuntimeException('Delivery profile migration state is malformed.');
        }
        if (! in_array($state['schema_version'], [ 1, self::STATE_VERSION ], true) || ! is_string($state['status'])) {
            throw new RuntimeException('Delivery profile migration state version is unsupported.');
        }
        if (! in_array($state['status'], [ self::STATUS_IN_PROGRESS, self::STATUS_COMPLETE ], true)) {
            throw new RuntimeException('Delivery profile migration status is unsupported.');
        }
        $state['legacy_instance_ids'] = $this->normalizedInstanceIds($state['legacy_instance_ids']);

        return $state;
    }

    /**
     * @param mixed $ids
     * @return int[]
     */
    private function normalizedInstanceIds($ids): array
    {
        if (! is_array($ids)) {
            throw new RuntimeException('Delivery profile legacy instance IDs are malformed.');
        }
        $normalized = [];
        foreach ($ids as $id) {
            if (! is_int($id) || 1 > $id) {
                throw new RuntimeException('Delivery profile legacy instance ID is invalid.');
            }
            $normalized[] = $id;
        }
        if (count($normalized) !== count(array_unique($normalized))) {
            throw new RuntimeException('Delivery profile legacy instance IDs are duplicated.');
        }
        sort($normalized, SORT_NUMERIC);

        return $normalized;
    }

    /** @param array<string,mixed> $globalProfile */
    private function migrateInstanceToInheritance(int $instanceId, array $globalProfile): void
    {
        $optionName = self::instanceOptionName($instanceId);
        $absent = new \stdClass();
        $stored = $this->option($optionName, $absent);
        if (is_array($stored) && $this->isStrictDocument($stored)) {
            if (ShippingProfileInstanceDocumentCodec::MODE_OVERRIDE === $stored['profile_mode']) {
                $this->persistExact(
                    $optionName,
                    ShippingProfileInstanceDocumentCodec::inheriting($stored['profile_override']),
                    true,
                );
            }
            return;
        }
        if ($absent !== $stored && ! is_array($stored)) {
            throw new RuntimeException('Legacy shipping instance settings are malformed.');
        }

        try {
            $legacySettings = is_array($stored) ? $stored : [];
            $legacy = ShippingInstanceSettingsCodec::normalize($legacySettings);
        } catch (InvalidArgumentException $exception) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception chaining is not output.
            throw new RuntimeException('Legacy shipping instance settings cannot be migrated.', 0, $exception);
        }
        unset($legacy[ SettingsSchema::INSTANCE_TITLE ]);
        $override = DeliveryProfileCodec::normalize([
            'schema_version' => DeliveryProfileCodec::SCHEMA_VERSION,
            'shipping' => $legacy,
            'product_physical_fallback' => $globalProfile['product_physical_fallback'],
            'item_services' => $globalProfile['item_services'],
        ]);
        $this->persistExact(
            $optionName,
            ShippingProfileInstanceDocumentCodec::inheriting($override),
            true,
        );
    }

    /** @return array<string,mixed> */
    private function strictInstanceDocument(int $instanceId): array
    {
        $stored = $this->option(self::instanceOptionName($instanceId), null);
        if (! is_array($stored)) {
            throw new RuntimeException('Migrated shipping instance settings are missing.');
        }
        try {
            return ShippingProfileInstanceDocumentCodec::normalize($stored);
        } catch (InvalidArgumentException $exception) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception chaining is not output.
            throw new RuntimeException('Migrated shipping instance settings failed verification.', 0, $exception);
        }
    }

    /** @param array<string,mixed> $document */
    private function isStrictDocument(array $document): bool
    {
        try {
            ShippingProfileInstanceDocumentCodec::normalize($document);
            return true;
        } catch (InvalidArgumentException $exception) {
            return false;
        }
    }

    /**
     * @param mixed $default
     * @return mixed
     */
    private function option(string $name, $default)
    {
        return call_user_func($this->readOption, $name, $default);
    }

    /** @param array<string,mixed> $value */
    private function persistExact(string $name, array $value, bool $autoload): void
    {
        $current = $this->option($name, null);
        if ($current === $value) {
            return;
        }
        $updated = call_user_func($this->writeOption, $name, $value, $autoload);
        if (true !== $updated && $this->option($name, null) !== $value) {
            throw new LogicException('Delivery profile migration option could not be persisted.');
        }
    }

    private static function instanceOptionName(int $instanceId): string
    {
        return 'woocommerce_' . RateIds::METHOD . '_' . $instanceId . '_settings';
    }
}
