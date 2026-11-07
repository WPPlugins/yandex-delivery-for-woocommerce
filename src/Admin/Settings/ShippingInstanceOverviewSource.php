<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Settings;

interface ShippingInstanceOverviewSource
{
    /** @return ShippingInstanceOverview[] in deterministic zone/instance order. */
    public function list(): array;
}
