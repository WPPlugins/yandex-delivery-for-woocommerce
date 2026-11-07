<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Module\Admin;

use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Composition\Admin\AdminRegistrar;
use Yandex\Delivery\WooCommerce\Module\Bootstrap\FeatureModule;
use Yandex\Delivery\WooCommerce\Privacy\PrivacyRegistrar;

/** The single WordPress registration boundary for the admin feature. */
final class AdminModule implements FeatureModule
{
    /** @var AdminRegistrar */
    private $registrar;

    /** @var PrivacyRegistrar|null */
    private $privacy;

    public function __construct(AdminRegistrar $registrar, ?PrivacyRegistrar $privacy = null)
    {
        $this->registrar = $registrar;
        $this->privacy   = $privacy;
    }

    public static function forWordPress(): self
    {
        global $wpdb;
        /** @var \wpdb $wpdb */

        return new self(AdminRegistrar::forWordPress(), PrivacyRegistrar::forWordPress($wpdb));
    }

    public function register(): void
    {
        $this->registrar->register();
        if (null !== $this->privacy) {
            $this->privacy->register();
        }
    }
}
