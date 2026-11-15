<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Ports;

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

/**
 * Core contract implemented by the Yandex Delivery transport adapter.
 */
interface DeliveryApi
{
    public function quote(QuoteRequest $request): DeliveryQuote;

    public function createOffer(CreateShipmentRequest $request): Offer;

    public function confirmOffer(ConfirmShipmentRequest $request): ConfirmedShipment;

    public function getRequestHistory(string $requestId): ShipmentStatus;

    public function getRequestInfo(string $requestId): ShipmentTrackingInfo;

    public function cancelRequest(string $requestId): CancellationAccepted;

    public function reconcileByOperatorRequestId(string $operatorRequestId): ReconciliationResult;
}
