<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Settings;

interface SettingsOverviewSource
{
    /** @param array<string,mixed> $settings */
    public function read(array $settings): SettingsOverview;
}
