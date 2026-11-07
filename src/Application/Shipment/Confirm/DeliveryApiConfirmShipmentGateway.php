<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Shipment\Confirm;

use Yandex\Delivery\WooCommerce\Domain\Dto\ConfirmShipmentRequest;
use Yandex\Delivery\WooCommerce\Ports\DeliveryApi;

/** Adapts the provider contract without allowing offer selection or replacement. */
final class DeliveryApiConfirmShipmentGateway implements ConfirmShipmentGateway
{
    /** @var DeliveryApi */
    private $api;

    public function __construct(DeliveryApi $api)
    {
        $this->api = $api;
    }

    public function confirm(ConfirmShipmentRequest $request): ConfirmationResponse
    {
        $confirmed = $this->api->confirmOffer($request);

        return new ConfirmationResponse(
            $confirmed->getRequestId(),
            'CONFIRM_RESPONSE_OBSERVED',
            $confirmed->getTrackingUrl(),
            $confirmed->getLogisticsStatus(),
        );
    }
}
