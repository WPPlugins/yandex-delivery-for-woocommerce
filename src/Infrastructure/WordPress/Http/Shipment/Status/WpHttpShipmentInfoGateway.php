<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\Shipment\Status;

use Yandex\Delivery\WooCommerce\Application\Shipment\Status\ShipmentInfoGateway;
use Yandex\Delivery\WooCommerce\Application\Shipment\Status\ShipmentStatusData;

final class WpHttpShipmentInfoGateway extends AbstractWpHttpShipmentStatusGateway implements ShipmentInfoGateway
{
    public function poll(string $shipmentKey): ShipmentStatusData
    {
        $requestId = $this->requestId($shipmentKey);

        return $this->fetchInfo($requestId);
    }
}
