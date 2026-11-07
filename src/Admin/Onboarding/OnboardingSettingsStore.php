<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Onboarding;

/**
 * Persistence boundary for the non-secret admin settings document.
 */
interface OnboardingSettingsStore
{
    /**
     * @return array<string, mixed>
     */
    public function read(): array;

    /**
     * @param array<string, mixed> $settings
     */
    public function write(array $settings): void;
}
