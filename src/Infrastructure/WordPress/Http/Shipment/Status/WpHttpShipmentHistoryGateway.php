<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\Shipment\Status;

use Yandex\Delivery\WooCommerce\Application\Shipment\Status\ShipmentHistoryGateway;
use Yandex\Delivery\WooCommerce\Application\Shipment\Status\ShipmentStatusData;

final class WpHttpShipmentHistoryGateway extends AbstractWpHttpShipmentStatusGateway implements ShipmentHistoryGateway
{
    public function poll(string $shipmentKey): ShipmentStatusData
    {
        $requestId = $this->requestId($shipmentKey);

        return $this->fetchHistory($requestId);
    }
}
