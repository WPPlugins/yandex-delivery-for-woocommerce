<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Shipment\Handoff;

use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\Shipment\Input\ShipmentInputRecord;

final class ShipmentHandoffResult
{
    /** @var ShipmentInputRecord[] */ private $prepared;
    /** @var ShipmentHandoffRejection[] */ private $rejections;
    /**
     * @param ShipmentInputRecord[] $prepared
     * @param ShipmentHandoffRejection[] $rejections
     */
    public function __construct(array $prepared, array $rejections)
    {
        foreach ($prepared as $reference) {
            if (! $reference instanceof ShipmentInputRecord) {
                throw new \InvalidArgumentException('Prepared shipment input is invalid.');
            }
        }
        foreach ($rejections as $rejection) {
            if (! $rejection instanceof ShipmentHandoffRejection) {
                throw new \InvalidArgumentException('Shipment handoff rejection is invalid.');
            }
        }
        $this->prepared = array_values($prepared);
        $this->rejections = array_values($rejections);
    }
    /** @return ShipmentInputRecord[] */ public function getPrepared(): array
    {
        return $this->prepared;
    }
    /** @return ShipmentHandoffRejection[] */ public function getRejections(): array
    {
        return $this->rejections;
    }
    public function isComplete(): bool
    {
        return [] === $this->rejections;
    }
}
