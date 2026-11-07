<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Shipment\Create;

use Yandex\Delivery\WooCommerce\Domain\Dto\CreateShipmentRequest;
use Yandex\Delivery\WooCommerce\Domain\Dto\ShipmentExecutionResult;

/**
 * External boundary for the one create-offer request.
 */
interface CreateShipmentOfferGateway
{
    /**
     * Returns only an observed provider response. An unobserved result must be
     * represented explicitly by ShipmentExecutionResult::unknown().
     */
    public function createOffer(CreateShipmentRequest $request): ShipmentExecutionResult;
}
