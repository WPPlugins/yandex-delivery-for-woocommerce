<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Shipment\Confirm;

use Yandex\Delivery\WooCommerce\Domain\Dto\ConfirmShipmentRequest;

interface ConfirmShipmentGateway
{
    public function confirm(ConfirmShipmentRequest $request): ConfirmationResponse;
}
