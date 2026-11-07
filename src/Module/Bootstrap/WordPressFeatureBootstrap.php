<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Module\Bootstrap;

use Yandex\Delivery\WooCommerce\Module\Admin\AdminModule;
use Yandex\Delivery\WooCommerce\Module\Checkout\CheckoutModule;
use Yandex\Delivery\WooCommerce\Module\Customer\CustomerModule;
use Yandex\Delivery\WooCommerce\Module\Merchant\MerchantModule;

/**
 * Composes the canonical WordPress feature modules without owning their policy.
 */
final class WordPressFeatureBootstrap
{
    /**
     * @var FeatureModule[]
     */
    private $modules;

    /**
     * @var string[]
     */
    private $missingModules;

    /**
     * @var bool
     */
    private $registered = false;

    /**
     * @var bool
     */
    private $activated = false;

    /**
     * @var bool
     */
    private $deactivated = false;

    /**
     * @param FeatureModule[] $modules
     * @param string[]        $missingModules
     */
    public function __construct(array $modules, array $missingModules = [])
    {
        $this->modules        = $modules;
        $this->missingModules = $missingModules;
    }

    /**
     * Build the graph from the canonical modules that are present in this build.
     *
     * @return self
     */
    public static function forWordPress(): self
    {
        $modules = [];
        $missing = [];

        foreach (self::canonicalModuleFactories() as $moduleClass => $factory) {
            if (! class_exists($moduleClass)) {
                $missing[] = $moduleClass;

                continue;
            }

            $module = $factory();
            if (! $module instanceof FeatureModule) {
                $missing[] = $moduleClass;

                continue;
            }

            $modules[] = $module;
        }

        return new self($modules, $missing);
    }

    /**
     * Register every available module once, preserving canonical order.
     *
     * @return void
     */
    public function register(): void
    {
        if ($this->registered) {
            return;
        }

        foreach ($this->modules as $module) {
            $module->register();
        }

        $this->registered = true;
    }

    /**
     * Invoke optional activation lifecycle operations once.
     *
     * @return void
     */
    public function activate(): void
    {
        if ($this->activated) {
            return;
        }

        foreach ($this->modules as $module) {
            if ($module instanceof FeatureModuleLifecycle) {
                $module->activate();
            }
        }

        $this->activated = true;
    }

    /**
     * Invoke optional deactivation lifecycle operations once.
     *
     * @return void
     */
    public function deactivate(): void
    {
        if ($this->deactivated) {
            return;
        }

        foreach ($this->modules as $module) {
            if ($module instanceof FeatureModuleLifecycle) {
                $module->deactivate();
            }
        }

        $this->deactivated = true;
    }

    /** @return string[] */
    public function missingModules(): array
    {
        return $this->missingModules;
    }

    /** @return array<string, callable():FeatureModule> */
    private static function canonicalModuleFactories(): array
    {
        return [
            AdminModule::class => static function (): FeatureModule {
                return AdminModule::forWordPress();
            },
            CheckoutModule::class => static function (): FeatureModule {
                return CheckoutModule::forWordPress();
            },
            MerchantModule::class => static function (): FeatureModule {
                return MerchantModule::forWordPress();
            },
            CustomerModule::class => static function (): FeatureModule {
                return CustomerModule::forWordPress();
            },
        ];
    }
}
