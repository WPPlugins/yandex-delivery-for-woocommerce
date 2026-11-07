<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Module\Merchant;

use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Composition\Merchant\MerchantRegistrar;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Composition\Merchant\Runtime\MerchantRuntimeBundleFactory;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Logging\WooCommerceErrorLogger;
use Yandex\Delivery\WooCommerce\Module\Bootstrap\FeatureModule;
use Yandex\Delivery\WooCommerce\Module\Bootstrap\FeatureModuleLifecycle;
use Yandex\Delivery\WooCommerce\Module\Runtime\ActionSchedulerRuntime;

/** Live merchant feature boundary. */
final class MerchantModule implements FeatureModule, FeatureModuleLifecycle
{
    /** @var MerchantRegistrar */ private $registrar;
    /** @var ActionSchedulerRuntime */ private $actionScheduler;
    /** @var bool */ private $registered = false;
    /** @var bool */ private $activated = false;
    /** @var bool */ private $deactivated = false;

    public function __construct(MerchantRegistrar $registrar, ActionSchedulerRuntime $actionScheduler)
    {
        $this->registrar = $registrar;
        $this->actionScheduler = $actionScheduler;
    }

    public static function forWordPress(): self
    {
        $bundle = MerchantRuntimeBundleFactory::sharedForWordPress();

        return new self(
            new MerchantRegistrar($bundle, new WooCommerceErrorLogger()),
            $bundle->actionScheduler(),
        );
    }

    public function register(): void
    {
        if ($this->registered) {
            return;
        }
        $this->registrar->register();
        add_action('init', [ $this, 'upgradeRuntime' ], 10, 0);
        $this->registered = true;
    }

    public function upgradeRuntime(): void
    {
        $this->actionScheduler->upgrade();
    }

    public function activate(): void
    {
        if ($this->activated) {
            return;
        }
        $this->actionScheduler->activate();
        $this->activated = true;
    }

    public function deactivate(): void
    {
        if ($this->deactivated) {
            return;
        }
        $this->actionScheduler->deactivate();
        $this->deactivated = true;
    }
}
