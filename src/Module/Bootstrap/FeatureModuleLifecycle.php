<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Module\Bootstrap;

/**
 * Optional plugin lifecycle operations for a feature module.
 */
interface FeatureModuleLifecycle
{
    /**
     * @return void
     */
    public function activate(): void;

    /**
     * @return void
     */
    public function deactivate(): void;
}
