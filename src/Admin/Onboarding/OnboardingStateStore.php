<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Onboarding;

/**
 * Persistence boundary for progress in the onboarding wizard.
 *
 * This state deliberately contains only workflow progress. It must never be
 * used as the settings document or as a secret-storage substitute.
 */
interface OnboardingStateStore
{
    /**
     * @return array<string, mixed>
     */
    public function read(): array;

    /**
     * @param array<string, mixed> $state
     */
    public function write(array $state): void;
}
