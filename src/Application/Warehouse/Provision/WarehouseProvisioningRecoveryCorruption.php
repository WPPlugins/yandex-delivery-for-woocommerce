<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Warehouse\Provision;

use RuntimeException;

/** The recovery option cannot safely be interpreted. */
final class WarehouseProvisioningRecoveryCorruption extends RuntimeException
{
}
