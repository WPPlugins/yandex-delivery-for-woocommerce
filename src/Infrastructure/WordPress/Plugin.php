<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress;

use Throwable;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Composition\Checkout\CheckoutSessionRequestLock;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\InitialSchemaInstaller;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\Warehouse\DatabaseWarehouseRepository;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Settings\HandoffSettings;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\SchemaVersion;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Settings\DeliveryProfile\WordPressDeliveryProfileMigration;
use Yandex\Delivery\WooCommerce\Module\Bootstrap\WordPressFeatureBootstrap;

/**
 * WordPress-facing plugin lifecycle entry point.
 */
final class Plugin
{
    public const TEXT_DOMAIN                 = 'yandex-delivery-for-woocommerce';
    public const MINIMUM_PHP_VERSION         = '7.4';
    public const MINIMUM_WORDPRESS_VERSION   = '6.2';
    public const MINIMUM_WOOCOMMERCE_VERSION = '7.3.0';

    /**
     * @var bool
     */
    private static $booted = false;

    /**
     * @var string
     */
    private static $pluginFile = '';

    /**
     * @var WordPressFeatureBootstrap|null
     */
    private static $featureBootstrap;

    /** @var WordPressDeliveryProfileMigration|null */
    private static $deliveryProfileMigration;

    /**
     * @var bool
     */
    private static $registered = false;

    public static function register(string $pluginFile): void
    {
        if (self::$registered) {
            return;
        }

        self::$pluginFile = $pluginFile;
        add_action('before_woocommerce_init', [ self::class, 'declareHposCompatibility' ]);
        add_action('plugins_loaded', [ self::class, 'loadTextDomain' ], 5);
        add_action('plugins_loaded', [ self::class, 'boot' ], 20);
        register_activation_hook($pluginFile, [ self::class, 'activate' ]);
        register_deactivation_hook($pluginFile, [ self::class, 'deactivate' ]);
        self::$registered = true;
    }

    public static function loadTextDomain(): void
    {
        if (! function_exists('load_plugin_textdomain') || ! function_exists('plugin_basename')) {
            return;
        }

        // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- ZIP installations outside WordPress.org need the bundled translations.
        load_plugin_textdomain(
            self::TEXT_DOMAIN,
            false,
            dirname(plugin_basename(self::$pluginFile)) . '/languages',
        );
    }

    public static function declareHposCompatibility(): void
    {
        HposCompatibility::declare(self::$pluginFile);
    }

    public static function activate(): void
    {
        $result = self::checkEnvironment();
        if (! $result->isCompatible()) {
            AdminNotice::register(self::buildErrorMessage($result));

            return;
        }

        self::installSchema();
        self::featureBootstrap()->activate();
        ActivationNotice::markForDisplay();
    }

    public static function deactivate(): void
    {
        self::featureBootstrap()->deactivate();
    }

    public static function boot(): void
    {
        if (self::$booted) {
            return;
        }

        $result = self::checkEnvironment();

        if (! $result->isCompatible()) {
            AdminNotice::register(self::buildErrorMessage($result));

            return;
        }

        // WordPress updates do not run the activation hook.
        if (in_array((int) get_option(SchemaVersion::OPTION_NAME, 0), [1, 2], true)) {
            try {
                self::installSchema();
            } catch (Throwable $exception) {
                AdminNotice::register(__(
                    'Yandex Delivery database update failed. Retry the update before using delivery operations.',
                    'yandex-delivery-for-woocommerce',
                ));
                return;
            }
        }

        if (SchemaVersion::CURRENT === (int) get_option(SchemaVersion::OPTION_NAME, 0)) {
            self::migrateHandoff();
        }

        (new CheckoutSessionRequestLock())->register();
        self::featureBootstrap()->register();
        self::registerDeliveryProfileMigration();
        ActivationNotice::register();
        self::$booted = true;
        do_action('yandex_delivery_woocommerce_loaded');
    }

    private static function featureBootstrap(): WordPressFeatureBootstrap
    {
        if (null === self::$featureBootstrap) {
            self::$featureBootstrap = WordPressFeatureBootstrap::forWordPress();
        }

        return self::$featureBootstrap;
    }

    private static function migrateHandoff(): void
    {
        try {
            (new HandoffSettings())->migrate(static function () {
                global $wpdb;

                $default = (new DatabaseWarehouseRepository($wpdb))->findDefault();
                if ('' !== $wpdb->last_error) {
                    throw new \RuntimeException('Could not load the legacy handoff setting.');
                }

                return $default;
            });
        } catch (Throwable $exception) {
            // Keep legacy catalog resolution available and retry the migration on the next request.
            do_action('yandex_delivery_handoff_migration_failed', $exception);
        }
    }

    private static function registerDeliveryProfileMigration(): void
    {
        try {
            if (null === self::$deliveryProfileMigration) {
                self::$deliveryProfileMigration = WordPressDeliveryProfileMigration::forWordPress();
            }
            self::$deliveryProfileMigration->register();
            self::$deliveryProfileMigration->run();
        } catch (Throwable $exception) {
            if (function_exists('do_action')) {
                do_action('yandex_delivery_profile_migration_failed', $exception);
            }
        }
    }

    private static function installSchema(): void
    {
        global $wpdb;
        /** @var \wpdb $wpdb */

        InitialSchemaInstaller::forWordPress($wpdb)->install();
    }

    private static function checkEnvironment(): CompatibilityResult
    {
        global $wp_version;

        $checker = new CompatibilityChecker(
            self::MINIMUM_PHP_VERSION,
            self::MINIMUM_WORDPRESS_VERSION,
            self::MINIMUM_WOOCOMMERCE_VERSION,
        );

        return $checker->check(
            PHP_VERSION,
            (string) $wp_version,
            defined('WC_VERSION') ? (string) WC_VERSION : null,
        );
    }

    private static function buildErrorMessage(CompatibilityResult $result): string
    {
        switch ($result->getErrorCode()) {
            case CompatibilityChecker::ERROR_PHP:
                return sprintf(
                    /* translators: 1: minimum PHP version, 2: current PHP version. */
                    __(
                        'Yandex Delivery for WooCommerce requires PHP %1$s or newer. The current version is %2$s.',
                        'yandex-delivery-for-woocommerce',
                    ),
                    $result->getRequiredVersion(),
                    $result->getCurrentVersion(),
                );
            case CompatibilityChecker::ERROR_WORDPRESS:
                return sprintf(
                    /* translators: 1: minimum WordPress version, 2: current WordPress version. */
                    __(
                        // phpcs:ignore Generic.Files.LineLength.TooLong -- Translation strings remain contiguous for extraction.
                        'Yandex Delivery for WooCommerce requires WordPress %1$s or newer. The current version is %2$s.',
                        'yandex-delivery-for-woocommerce',
                    ),
                    $result->getRequiredVersion(),
                    $result->getCurrentVersion(),
                );
            case CompatibilityChecker::ERROR_WOOCOMMERCE_MISSING:
                return __(
                    'Yandex Delivery for WooCommerce requires the WooCommerce plugin to be installed and active.',
                    'yandex-delivery-for-woocommerce',
                );
            case CompatibilityChecker::ERROR_WOOCOMMERCE:
                return sprintf(
                    /* translators: 1: minimum WooCommerce version, 2: current WooCommerce version. */
                    __(
                        // phpcs:ignore Generic.Files.LineLength.TooLong -- Translation strings remain contiguous for extraction.
                        'Yandex Delivery for WooCommerce requires WooCommerce %1$s or newer. The current version is %2$s.',
                        'yandex-delivery-for-woocommerce',
                    ),
                    $result->getRequiredVersion(),
                    $result->getCurrentVersion(),
                );
            default:
                return __(
                    'Yandex Delivery for WooCommerce could not be started because the environment is incompatible.',
                    'yandex-delivery-for-woocommerce',
                );
        }
    }
}
