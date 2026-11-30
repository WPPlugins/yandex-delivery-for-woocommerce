<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Shipment\Create;

use LogicException;
use Yandex\Delivery\WooCommerce\Domain\Dto\CreateShipmentRequest;
use Yandex\Delivery\WooCommerce\Domain\Dto\Offer;
use Yandex\Delivery\WooCommerce\Domain\Dto\ShipmentExecutionResult;
use Yandex\Delivery\WooCommerce\Domain\Model\Shipment;
use Yandex\Delivery\WooCommerce\Domain\Model\ShipmentState;
use Yandex\Delivery\WooCommerce\Ports\ShipmentRepository;

/**
 * Persists each create-offer boundary around exactly one provider call.
 */
final class CreateShipmentOffer
{
    /** @var ShipmentRepository */
    private $shipments;

    /** @var CreateShipmentOfferGateway */
    private $gateway;

    public function __construct(ShipmentRepository $shipments, CreateShipmentOfferGateway $gateway)
    {
        $this->shipments = $shipments;
        $this->gateway   = $gateway;
    }

    /** @param callable(string, ?Offer): void|null $beforeSaveOffer */
    public function execute(CreateShipmentRequest $request, ?callable $beforeSaveOffer = null): Shipment
    {
        $shipment = new Shipment(
            $request->getShipmentKey(),
            $request->getQuote()->getPackageIdentity(),
            ShipmentState::initial(),
            $request->getPaymentDecision(),
            $request->getQuote()->getFingerprint(),
            $request->getOperatorRequestId(),
            null,
            null,
            null,
            null,
            $request->getShipmentData()->getSourcePlatformStationId(),
        );
        $pending = $shipment->transitionTo(
            ShipmentState::fromString(ShipmentState::CREATE_SENT),
            ShipmentExecutionResult::proven('CREATE_PENDING', 'Create shipment offer is pending.'),
        );
        $this->shipments->save($pending);

        $response = $this->gateway->createOffer($request);
        if ($response->isUnknownOutcome()) {
            $this->persistManualAction($pending, $response);
            throw new LogicException('A create shipment offer response was not observed.');
        }
        $offerId = $response->getOfferId();
        if (null === $offerId) {
            $this->persistManualAction(
                $pending,
                ShipmentExecutionResult::unknown($response->getEventType(), $response->getEvidence()),
            );
            throw new LogicException('A create shipment offer response must be observed and contain an offer ID.');
        }

        $offered = $pending->transitionTo(ShipmentState::fromString(ShipmentState::OFFER_RECEIVED), $response);
        if (null !== $beforeSaveOffer) {
            $beforeSaveOffer($offerId, $response->getOffer());
        }
        $this->shipments->save($offered);

        return $offered;
    }

    private function persistManualAction(Shipment $pending, ShipmentExecutionResult $outcome): void
    {
        $this->shipments->save($pending->requireManualAction($outcome));
    }
}
