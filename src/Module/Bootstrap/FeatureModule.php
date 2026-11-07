<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Module\Bootstrap;

/**
 * A WordPress feature's registration boundary.
 *
 * Implementations must make register() idempotent. The bootstrap also calls it
 * at most once so a plugin lifecycle retry cannot duplicate WordPress hooks.
 */
interface FeatureModule
{
    /**
     * Register the feature's WordPress integration.
     *
     * @return void
     */
    public function register(): void;
}
