<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Module\Customer;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Customer\Delivery\{
    CustomerDeliveryRenderer,
    CustomerDeliveryViewReader,
    CustomerOrderAccessPolicy,
};
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Composition\Customer\CustomerDeliveryRegistrar;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\Shipment\Customer\WpdbCustomerShipmentSnapshotReader;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\TableNames;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\Warehouse\WordPressWarehouseSiteId;
use Yandex\Delivery\WooCommerce\Module\Bootstrap\FeatureModule;

/** Read-only customer delivery surface. */
final class CustomerModule implements FeatureModule
{
    /** @var CustomerDeliveryRegistrar */ private $registrar;
    /** @var bool */ private $registered = false;

    public function __construct(CustomerDeliveryRegistrar $registrar)
    {
        $this->registrar = $registrar;
    }

    public static function forWordPress(): self
    {
        global $wpdb;
        if (! $wpdb instanceof \wpdb || ! is_string($wpdb->prefix) || '' === $wpdb->prefix) {
            throw new InvalidArgumentException('A valid WordPress database connection is required.');
        }
        $reader = new CustomerDeliveryViewReader(
            new WpdbCustomerShipmentSnapshotReader(
                $wpdb,
                new TableNames($wpdb->prefix),
                WordPressWarehouseSiteId::resolve($wpdb),
            ),
        );

        return new self(new CustomerDeliveryRegistrar(
            $reader,
            new CustomerDeliveryRenderer(),
            new CustomerOrderAccessPolicy(),
        ));
    }

    public function register(): void
    {
        if ($this->registered) {
            return;
        }
        $this->registrar->register();
        $this->registered = true;
    }
}
