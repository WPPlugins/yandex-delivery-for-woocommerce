<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\Shipment\Execution;

use Yandex\Delivery\WooCommerce\Application\Shipment\Create\CreateShipmentOfferGateway;
use Yandex\Delivery\WooCommerce\Domain\Dto\CreateShipmentRequest;
use Yandex\Delivery\WooCommerce\Domain\Dto\ShipmentExecutionResult;
use Yandex\Delivery\WooCommerce\Ports\DeliveryApi;

/**
 * The production create boundary returns an offer only when the provider
 * response was observed. It deliberately does not manufacture an offer after
 * an exception or attempt to recover/replay one here.
 */
final class DeliveryApiCreateShipmentOfferGateway implements CreateShipmentOfferGateway
{
    /** @var DeliveryApi */
    private $api;

    public function __construct(DeliveryApi $api)
    {
        $this->api = $api;
    }

    public function createOffer(CreateShipmentRequest $request): ShipmentExecutionResult
    {
        $offer = $this->api->createOffer($request);

        return ShipmentExecutionResult::proven(
            'CREATE_RESPONSE_OBSERVED',
            'CREATE_RESPONSE_OBSERVED',
            $offer->getOfferId(),
            null,
            null,
            null,
            $offer,
        );
    }
}
