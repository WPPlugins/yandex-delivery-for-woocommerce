<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\Shipment\Cancellation;

use RuntimeException;
use Yandex\Delivery\WooCommerce\Application\Shipment\Cancel\ShipmentCancellationGateway;
use Yandex\Delivery\WooCommerce\Application\Shipment\Cancel\ShipmentCancellationException;
use Yandex\Delivery\WooCommerce\Application\Shipment\Cancel\ShipmentCancellationResult;
use Yandex\Delivery\WooCommerce\Domain\Model\Shipment;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\ShipmentKey;
use Yandex\Delivery\WooCommerce\Ports\DeliveryApi;
use Yandex\Delivery\WooCommerce\Ports\DeliveryApiErrorException;
use Yandex\Delivery\WooCommerce\Ports\ShipmentRepository;

/** Provider adapter: action input never supplies a provider request identifier. */
final class DeliveryApiShipmentCancellationGateway implements ShipmentCancellationGateway
{
    /** @var ShipmentRepository */ private $shipments;
    /** @var DeliveryApi */ private $api;

    public function __construct(ShipmentRepository $shipments, DeliveryApi $api)
    {
        $this->shipments = $shipments;
        $this->api = $api;
    }

    public function cancel(string $shipmentKey): ShipmentCancellationResult
    {
        $shipment = $this->shipments->find($this->key($shipmentKey));
        if (
            ! $shipment instanceof Shipment
            || 'CONFIRMED' !== $shipment->getState()->getValue()
            || null === $shipment->getRequestId()
            || '' === trim($shipment->getRequestId())
        ) {
            throw new RuntimeException('A confirmed durable provider request is required.');
        }
        try {
            $this->api->cancelRequest($shipment->getRequestId());
        } catch (DeliveryApiErrorException $exception) {
            if ('cancellation_rejected' === $exception->getApiCode()) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve typed provider evidence.
                throw new ShipmentCancellationException('cancellation_rejected', $exception);
            }
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve typed transport evidence.
            throw $exception;
        }
        return ShipmentCancellationResult::accepted();
    }

    private function key(string $serialized): ShipmentKey
    {
        try {
            return ShipmentKey::fromKey($serialized);
        } catch (\InvalidArgumentException $exception) {
            throw new RuntimeException('Shipment key is invalid.');
        }
    }
}
