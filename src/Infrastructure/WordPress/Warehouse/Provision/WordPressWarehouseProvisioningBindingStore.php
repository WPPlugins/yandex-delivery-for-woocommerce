<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Warehouse\Provision;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Application\Warehouse\Provision\WarehouseProvisioningBinding;
use Yandex\Delivery\WooCommerce\Application\Warehouse\Provision\WarehouseProvisioningBindingStore;
use Yandex\Delivery\WooCommerce\Application\Warehouse\Provision\WarehouseProvisioningRecoveryCorruption;

/** WordPress option adapter for versioned, non-secret recovery metadata. */
final class WordPressWarehouseProvisioningBindingStore implements WarehouseProvisioningBindingStore
{
    private const VERSION = 1;
    /** @var string */ private $optionName;

    public function __construct(string $optionName = 'yandex_delivery_warehouse_provisioning')
    {
        $this->optionName = $optionName;
    }

    public function read(): ?WarehouseProvisioningBinding
    {
        $absent = new \stdClass();
        $value  = get_option($this->optionName, $absent);
        if ($absent === $value) {
            return null;
        }
        if (! is_array($value) || ! array_key_exists('version', $value) || self::VERSION !== $value['version']) {
            throw new WarehouseProvisioningRecoveryCorruption('Warehouse provisioning recovery option is malformed.');
        }
        unset($value['version']);
        try {
            return WarehouseProvisioningBinding::fromArray($value);
        } catch (InvalidArgumentException $failure) {
            throw new WarehouseProvisioningRecoveryCorruption('Warehouse provisioning recovery option is invalid.');
        }
    }

    public function write(WarehouseProvisioningBinding $binding): void
    {
        $stored = array_merge([ 'version' => self::VERSION ], $binding->toArray());
        if (! update_option($this->optionName, $stored, false)) {
            throw new WarehouseProvisioningRecoveryCorruption(
                'Warehouse provisioning recovery option was not written.',
            );
        }
    }

    public function clear(): void
    {
        delete_option($this->optionName);
    }
}
