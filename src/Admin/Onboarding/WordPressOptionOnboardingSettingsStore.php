<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Onboarding;

use InvalidArgumentException;
use LogicException;
use Yandex\Delivery\WooCommerce\Admin\Settings\SettingsSchema;
use Yandex\Delivery\WooCommerce\Security\Contour\ContourRegistry;

/**
 * WordPress option adapter for the non-secret settings document.
 */
final class WordPressOptionOnboardingSettingsStore implements OnboardingSettingsStore
{
    public const OPTION_NAME = SettingsSchema::OPTION_NAME;

    /** @var SettingsSchema */
    private $schema;

    public function __construct(?SettingsSchema $schema = null)
    {
        $this->schema = $schema ?? new SettingsSchema(ContourRegistry::createDefault());
    }

    /**
     * @return array<string, mixed>
     */
    public function read(): array
    {
        $absent = new \stdClass();
        $stored = get_option(self::OPTION_NAME, $absent);
        $settings = is_array($stored) ? $stored : [];

        try {
            $normalized = $this->schema->normalize($settings);
        } catch (InvalidArgumentException $exception) {
            $normalized = $this->schema->defaults();
        }

        if ($stored !== $absent && $normalized !== $stored) {
            $this->persist($normalized);
        }

        return $normalized;
    }

    /**
     * @param array<string, mixed> $settings
     */
    public function write(array $settings): void
    {
        $this->persist($this->schema->normalize($settings));
    }

    /** @param array<string, mixed> $settings */
    private function persist(array $settings): void
    {
        $current = get_option(self::OPTION_NAME, null);
        if ($current === $settings) {
            return;
        }
        if (! update_option(self::OPTION_NAME, $settings, false)) {
            throw new LogicException('Canonical Yandex Delivery settings could not be saved.');
        }
    }
}
