<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\Shipment\Execution;

use Yandex\Delivery\WooCommerce\Domain\Dto\CancellationAccepted;
use Yandex\Delivery\WooCommerce\Domain\Dto\ConfirmedShipment;
use Yandex\Delivery\WooCommerce\Domain\Dto\ConfirmShipmentRequest;
use Yandex\Delivery\WooCommerce\Domain\Dto\CreateShipmentRequest;
use Yandex\Delivery\WooCommerce\Domain\Dto\DeliveryQuote;
use Yandex\Delivery\WooCommerce\Domain\Dto\Offer;
use Yandex\Delivery\WooCommerce\Domain\Dto\QuoteRequest;
use Yandex\Delivery\WooCommerce\Domain\Dto\ReconciliationResult;
use Yandex\Delivery\WooCommerce\Domain\Dto\ShipmentStatus;
use Yandex\Delivery\WooCommerce\Domain\Dto\ShipmentTrackingInfo;
use Yandex\Delivery\WooCommerce\Ports\DeliveryApi;

/** Defers client materialization until a real DeliveryApi operation is run. */
final class LazyDeliveryApi implements DeliveryApi
{
    /** @var WordPressShipmentDeliveryApiProvider */
    private $provider;

    public function __construct(WordPressShipmentDeliveryApiProvider $provider)
    {
        $this->provider = $provider;
    }

    public function quote(QuoteRequest $request): DeliveryQuote
    {
        return $this->provider->get()->quote($request);
    }

    public function createOffer(CreateShipmentRequest $request): Offer
    {
        return $this->provider->get()->createOffer($request);
    }

    public function confirmOffer(ConfirmShipmentRequest $request): ConfirmedShipment
    {
        return $this->provider->get()->confirmOffer($request);
    }

    public function getRequestHistory(string $requestId): ShipmentStatus
    {
        return $this->provider->get()->getRequestHistory($requestId);
    }

    public function getRequestInfo(string $requestId): ShipmentTrackingInfo
    {
        return $this->provider->get()->getRequestInfo($requestId);
    }

    public function cancelRequest(string $requestId): CancellationAccepted
    {
        return $this->provider->get()->cancelRequest($requestId);
    }

    public function reconcileByOperatorRequestId(string $operatorRequestId): ReconciliationResult
    {
        return $this->provider->get()->reconcileByOperatorRequestId($operatorRequestId);
    }

    public function accountFingerprint(): string
    {
        return $this->provider->accountFingerprint();
    }
}
