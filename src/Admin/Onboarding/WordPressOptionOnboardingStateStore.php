<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Onboarding;

/**
 * WordPress option adapter for wizard progress.
 */
final class WordPressOptionOnboardingStateStore implements OnboardingStateStore
{
    public const OPTION_NAME = 'yandex_delivery_onboarding_state';

    /**
     * @return array<string, mixed>
     */
    public function read(): array
    {
        $state = get_option(self::OPTION_NAME, []);

        return is_array($state) ? $state : [];
    }

    /**
     * @param array<string, mixed> $state
     */
    public function write(array $state): void
    {
        update_option(self::OPTION_NAME, $state, false);
    }
}
