<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Shipment\Panel;

use Yandex\Delivery\WooCommerce\Domain\Dto\ShipmentExecutionResult;
use Yandex\Delivery\WooCommerce\Domain\Model\ShipmentState;
use Yandex\Delivery\WooCommerce\Domain\Policy\StatusPolicy;

/** Maps persisted identifiers to safe, localized labels at the merchant UI boundary. */
final class ShipmentLabelMapper
{
    public function shipmentState(string $state): string
    {
        switch ($state) {
            case ShipmentState::NEW:
                return _x('New', 'shipment state', 'yandex-delivery-for-woocommerce');
            case ShipmentState::CREATE_SENT:
                return _x('Creation requested', 'shipment state', 'yandex-delivery-for-woocommerce');
            case ShipmentState::OFFER_RECEIVED:
                return _x('Delivery offer received', 'shipment state', 'yandex-delivery-for-woocommerce');
            case ShipmentState::CONFIRM_SENT:
                return _x('Confirmation requested', 'shipment state', 'yandex-delivery-for-woocommerce');
            case ShipmentState::CONFIRMED:
                return _x('Confirmed', 'shipment state', 'yandex-delivery-for-woocommerce');
            case ShipmentState::MANUAL_ACTION_REQUIRED:
                return _x('Needs manual review', 'shipment state', 'yandex-delivery-for-woocommerce');
            default:
                return __('State unavailable', 'yandex-delivery-for-woocommerce');
        }
    }

    public function providerStatus(?string $status): string
    {
        $status = strtolower(trim((string) $status));
        switch ($status) {
            case 'created':
                return _x('Created', 'delivery status', 'yandex-delivery-for-woocommerce');
            case 'ready':
                return _x('Ready', 'delivery status', 'yandex-delivery-for-woocommerce');
            case 'ready_for_pickup':
                return _x('Ready for pickup', 'delivery status', 'yandex-delivery-for-woocommerce');
            case 'delivery_in_progress':
            case 'in_transit':
                return _x('In transit', 'delivery status', 'yandex-delivery-for-woocommerce');
            case 'delivery_delivered':
            case 'delivered':
                return _x('Delivered', 'delivery status', 'yandex-delivery-for-woocommerce');
            case 'particularly_delivered':
                return _x('Partially delivered', 'delivery status', 'yandex-delivery-for-woocommerce');
            case 'sorting_center_return_returned':
            case 'return_returned':
            case 'returned':
                return _x('Returned', 'delivery status', 'yandex-delivery-for-woocommerce');
            case 'sorting_center_return_preparing':
            case 'return_preparing':
                return _x('Return preparation', 'delivery status', 'yandex-delivery-for-woocommerce');
            case 'return_transportation_started':
                return _x('Return in transit', 'delivery status', 'yandex-delivery-for-woocommerce');
            case 'return_arrived_delivery':
                return _x('Return arrived at warehouse', 'delivery status', 'yandex-delivery-for-woocommerce');
            case 'return_ready_for_pickup':
                return _x('Return ready for pickup', 'delivery status', 'yandex-delivery-for-woocommerce');
            case 'error':
                return _x('Delivery error', 'delivery status', 'yandex-delivery-for-woocommerce');
            case 'cancelled':
            case 'canceled':
                return _x('Cancelled', 'delivery status', 'yandex-delivery-for-woocommerce');
            default:
                return __('Status unavailable', 'yandex-delivery-for-woocommerce');
        }
    }

    public function terminalOutcome(string $outcome): string
    {
        switch (strtoupper(trim($outcome))) {
            case StatusPolicy::DELIVERED:
                return _x('Delivered', 'terminal delivery outcome', 'yandex-delivery-for-woocommerce');
            case StatusPolicy::RETURNED:
                return _x('Returned', 'terminal delivery outcome', 'yandex-delivery-for-woocommerce');
            case StatusPolicy::CANCELLED:
                return _x('Cancelled', 'terminal delivery outcome', 'yandex-delivery-for-woocommerce');
            default:
                return __('Final status unavailable', 'yandex-delivery-for-woocommerce');
        }
    }

    public function eventType(string $eventType): string
    {
        switch (strtoupper(trim($eventType))) {
            case 'CREATE_PENDING':
                return __('Shipment creation queued', 'yandex-delivery-for-woocommerce');
            case 'CREATE_REQUEST':
                return __('Shipment creation requested', 'yandex-delivery-for-woocommerce');
            case 'CREATE_RESPONSE':
            case 'CREATE_RESPONSE_OBSERVED':
                return __('Shipment created', 'yandex-delivery-for-woocommerce');
            case 'OFFER_RECEIVED':
                return __('Delivery offer received', 'yandex-delivery-for-woocommerce');
            case 'CONFIRM':
            case 'CONFIRM_RESPONSE_OBSERVED':
                return __('Shipment confirmed', 'yandex-delivery-for-woocommerce');
            default:
                return __('Shipment event', 'yandex-delivery-for-woocommerce');
        }
    }

    public function eventOutcome(string $outcome): string
    {
        switch (strtoupper(trim($outcome))) {
            case ShipmentExecutionResult::OUTCOME_PROVEN:
                return _x('Confirmed', 'shipment event outcome', 'yandex-delivery-for-woocommerce');
            case ShipmentExecutionResult::OUTCOME_UNKNOWN:
                return _x('Needs review', 'shipment event outcome', 'yandex-delivery-for-woocommerce');
            default:
                return __('Details unavailable', 'yandex-delivery-for-woocommerce');
        }
    }
}
