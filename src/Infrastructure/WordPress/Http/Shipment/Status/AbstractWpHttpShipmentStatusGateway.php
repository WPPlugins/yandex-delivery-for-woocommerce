<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\Shipment\Status;

use RuntimeException;
use Throwable;
use Yandex\Delivery\WooCommerce\Application\Shipment\Status\ShipmentStatusData;
use Yandex\Delivery\WooCommerce\Domain\Policy\StatusPolicy;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\ProviderStatus;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\ShipmentKey;
use Yandex\Delivery\WooCommerce\Ports\DeliveryApi;
use Yandex\Delivery\WooCommerce\Ports\ErrorLogger;
use Yandex\Delivery\WooCommerce\Ports\ShipmentRepository;

abstract class AbstractWpHttpShipmentStatusGateway
{
    /** @var ShipmentRepository */
    private $shipments;

    /** @var DeliveryApi */
    private $client;
    /** @var ErrorLogger|null */
    private $logger;

    public function __construct(ShipmentRepository $shipments, DeliveryApi $client, ?ErrorLogger $logger = null)
    {
        $this->shipments = $shipments;
        $this->client    = $client;
        $this->logger    = $logger;
    }

    protected function requestId(string $shipmentKey): string
    {
        try {
            $key      = $this->shipmentKey($shipmentKey);
            $shipment = $this->shipments->find($key);
            if (null === $shipment) {
                throw new RuntimeException('Confirmed shipment is unavailable.');
            }
            $value = $shipment->getRequestId();
            if (is_string($value) && '' !== trim($value)) {
                return $value;
            }
        } catch (Throwable $exception) {
            $this->report('shipment_status.request_unavailable', 'request_id', $exception);
            throw new RuntimeException('Confirmed provider request is unavailable for status polling.');
        }

        throw new RuntimeException('Confirmed provider request is unavailable for status polling.');
    }

    private function shipmentKey(string $value): ShipmentKey
    {
        return ShipmentKey::fromKey($value);
    }

    protected function fetchHistory(string $requestId): ShipmentStatusData
    {
        try {
            $payload = $this->client->getRequestHistory($requestId);
            $history = $payload->getProviderStatusHistory();
            $current = $payload->getProviderStatus();
            if (null === $current) {
                return new ShipmentStatusData(null, null);
            }
            $outcome = $this->terminalOutcome($current);
            if (StatusPolicy::CANCELLED !== $outcome && ! $payload->isTerminal()) {
                $outcome = null;
            }
            if (
                null === $outcome && $this->returnLifecycleObservedCancellation($current, $history)
            ) {
                // Cancellation is the first durable outcome while the provider
                // continues the physical return. Keep polling, but apply the
                // cancellation decision immediately.
                $outcome = StatusPolicy::CANCELLED;
            }

            return new ShipmentStatusData(
                null,
                $outcome,
                $payload->isTerminal(),
                $history,
            );
        } catch (Throwable $exception) {
            $this->report('shipment_status.history_unavailable', 'history', $exception);
            throw new RuntimeException('Shipment status feed is unavailable.');
        }
    }

    protected function fetchInfo(string $requestId): ShipmentStatusData
    {
        try {
            $tracking = $this->client->getRequestInfo($requestId);
            return new ShipmentStatusData($tracking->getNumber(), null, null, [], $tracking->getUrl());
        } catch (Throwable $exception) {
            $this->report('shipment_status.info_unavailable', 'info', $exception);
            throw new RuntimeException('Shipment status feed is unavailable.');
        }
    }

    private function terminalOutcome(ProviderStatus $status): ?string
    {
        $status = strtolower($status->value());
        if (in_array($status, [ 'delivered', 'delivery_delivered', 'particularly_delivered' ], true)) {
            return StatusPolicy::DELIVERED;
        }
        if (in_array($status, [ 'returned', 'return_returned', 'sorting_center_return_returned' ], true)) {
            return StatusPolicy::RETURNED;
        }
        if (in_array($status, [ 'cancelled', 'canceled' ], true)) {
            return StatusPolicy::CANCELLED;
        }

        return null;
    }

    /**
     * A return can be the first status observed after a missed CANCELLED poll.
     * Infer only the cancellation outcome from a documented return lifecycle
     * status and an explicit cancellation in the persisted provider history;
     * an intermediate return alone must never be treated as a cancellation.
     *
     * @param ProviderStatus[] $history
     */
    private function returnLifecycleObservedCancellation(ProviderStatus $status, array $history): bool
    {
        $isReturnLifecycleStatus = in_array(
            strtolower($status->value()),
            [
                'sorting_center_return_preparing',
                'return_preparing',
                'return_transportation_started',
                'return_arrived_delivery',
                'return_ready_for_pickup',
            ],
            true,
        );
        if (! $isReturnLifecycleStatus) {
            return false;
        }

        foreach ($history as $observed) {
            if (in_array(strtolower($observed->value()), [ 'cancelled', 'canceled' ], true)) {
                return true;
            }
        }

        return false;
    }

    private function report(string $code, string $operation, Throwable $failure): void
    {
        if (null === $this->logger) {
            return;
        }
        try {
            $this->logger->error($code, [
                'component'    => 'shipment_status',
                'operation'    => $operation,
                'failure_type' => get_class($failure),
            ]);
        } catch (Throwable $loggingFailure) {
        }
    }
}
