<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress;

/**
 * Checks versions before any WooCommerce integration is registered.
 */
final class CompatibilityChecker
{
    public const ERROR_PHP                 = 'php';
    public const ERROR_WORDPRESS           = 'wordpress';
    public const ERROR_WOOCOMMERCE_MISSING = 'woocommerce_missing';
    public const ERROR_WOOCOMMERCE         = 'woocommerce';

    /**
     * @var string
     */
    private $minimumPhpVersion;

    /**
     * @var string
     */
    private $minimumWordPressVersion;

    /**
     * @var string
     */
    private $minimumWooCommerceVersion;

    public function __construct(
        string $minimumPhpVersion,
        string $minimumWordPressVersion,
        string $minimumWooCommerceVersion
    ) {
        $this->minimumPhpVersion         = $minimumPhpVersion;
        $this->minimumWordPressVersion   = $minimumWordPressVersion;
        $this->minimumWooCommerceVersion = $minimumWooCommerceVersion;
    }

    public function check(
        string $phpVersion,
        string $wordPressVersion,
        ?string $wooCommerceVersion
    ): CompatibilityResult {
        if (version_compare($phpVersion, $this->minimumPhpVersion, '<')) {
            return CompatibilityResult::incompatible(
                self::ERROR_PHP,
                $phpVersion,
                $this->minimumPhpVersion,
            );
        }

        if (version_compare($wordPressVersion, $this->minimumWordPressVersion, '<')) {
            return CompatibilityResult::incompatible(
                self::ERROR_WORDPRESS,
                $wordPressVersion,
                $this->minimumWordPressVersion,
            );
        }

        if (null === $wooCommerceVersion) {
            return CompatibilityResult::incompatible(self::ERROR_WOOCOMMERCE_MISSING);
        }

        if (version_compare($wooCommerceVersion, $this->minimumWooCommerceVersion, '<')) {
            return CompatibilityResult::incompatible(
                self::ERROR_WOOCOMMERCE,
                $wooCommerceVersion,
                $this->minimumWooCommerceVersion,
            );
        }

        return CompatibilityResult::compatible();
    }
}
